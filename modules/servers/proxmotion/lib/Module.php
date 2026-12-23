<?php

namespace Proxmotion\Whmcs;

use Exception;

/**
 * Everything the WHMCS module does for one service. proxmotion.php only
 * forwards WHMCS's calls here. Business logic stays in Proxmotion: this
 * class maps WHMCS services onto API calls and back.
 */
class Module
{
    /** Waits for a password reset to finish before showing the new password. */
    const RESET_WAIT_SECONDS = 20;

    /** How many of the newest backups the overview reads the exports of (Proxmotion allows 120 requests a minute). */
    const BACKUPS_WITH_EXPORTS = 10;

    /** @var array<string, mixed> */
    private $params;

    /** @var ApiClient */
    private $client;

    /** @var Lang */
    private $lang;

    /** @var ClientAreaPresenter */
    private $presenter;

    /** @var callable(int): void */
    private $sleep;

    /** @var ServiceStore|null */
    private $serviceStore = null;

    /** @var array<string, mixed>|null|false false: not looked up yet */
    private $server = false;

    /** @var StepUp|null */
    private $stepUp;

    /** @var bool whether sensitive actions need the customer's verification */
    private $verified = false;

    /**
     * @param array<string, mixed> $params
     * @param callable(int): void|null $sleep
     */
    public function __construct(array $params, ApiClient $client, ?callable $sleep = null, ?ServiceStore $serviceStore = null)
    {
        $this->params = $params;
        $this->client = $client;
        $this->lang = Lang::forParams($params);
        $this->presenter = new ClientAreaPresenter($this->lang, isset($params['serviceid']) ? (int) $params['serviceid'] : 0);
        $this->serviceStore = $serviceStore;
        $this->sleep = $sleep !== null ? $sleep : static function ($seconds) {
            sleep($seconds);
        };
    }

    public function setServiceStore(ServiceStore $serviceStore): void
    {
        $this->serviceStore = $serviceStore;
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function fromParams(array $params, ?Transport $transport = null): self
    {
        return new self($params, new ApiClient(self::baseUrl($params) . '/api/v1', self::token($params), $transport !== null ? $transport : new CurlTransport()));
    }

    /**
     * The panel's URL from the WHMCS server: https://<hostname or IP>[:port].
     *
     * @param array<string, mixed> $params
     */
    public static function baseUrl(array $params): string
    {
        $host = isset($params['serverhostname']) && trim((string) $params['serverhostname']) !== ''
            ? trim((string) $params['serverhostname'])
            : trim(isset($params['serverip']) ? (string) $params['serverip'] : '');
        $host = (string) preg_replace('#^https?://#i', '', rtrim($host, '/'));

        // A bare IPv6 address needs brackets in a URL (a port cannot be told apart otherwise).
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = '[' . $host . ']';
        }
        $secure = !isset($params['serversecure']) || !in_array($params['serversecure'], ['', false, 0, '0', 'off'], true);
        $scheme = $secure ? 'https' : 'http';
        $port = isset($params['serverport']) ? (int) $params['serverport'] : 0;
        $defaultPort = $secure ? 443 : 80;

        if (preg_match('/:\d+$|^\[.*\]:/', $host) !== 1 && $port > 0 && $port !== $defaultPort) {
            $host .= ':' . $port;
        }

        return $scheme . '://' . $host;
    }

    /**
     * The API token: the WHMCS server's password field, or its access hash
     * unless that holds the webhook signing secret (whsec_…).
     *
     * @param array<string, mixed> $params
     */
    private static function token(array $params): string
    {
        $password = isset($params['serverpassword']) ? trim((string) $params['serverpassword']) : '';
        $accessHash = trim(isset($params['serveraccesshash']) ? (string) $params['serveraccesshash'] : '');

        return $password !== '' || WebhookReceiver::isSecret($accessHash) ? $password : $accessHash;
    }

    /**
     * Sensitive actions of this module need an emailed code from now on
     * (Proxmotion docs/adr/0075): for customers, never for administrators or cron.
     * With null they are refused, as nobody can be verified.
     */
    public function requireVerification(?StepUp $stepUp): void
    {
        $this->verified = true;
        $this->stepUp = $stepUp;
    }

    /**
     * A secret of this WHMCS server for StepUp; '' without an API token.
     *
     * @param array<string, mixed> $params
     */
    public static function verificationSecret(array $params): string
    {
        $token = self::token($params);

        return $token === '' ? '' : hash_hmac('sha256', 'proxmotion-verification', $token);
    }

    /**
     * The idempotency key of a sensitive action. Called last, right before the
     * action is sent, with everything the action does: a customer's code counts
     * for exactly that.
     *
     * @param array<string, mixed> $parameters
     */
    private function authorize(string $operation, array $parameters, bool $repeatable = true): string
    {
        if (!$this->verified) {
            return $this->idempotencyKey($operation);
        }

        if ($this->stepUp === null) {
            throw new ApiException($this->lang->get('verify_unavailable'));
        }

        $server = $this->requireServer();

        // No code for an action Proxmotion would refuse anyway.
        if (isset($server['maintenance']) && is_array($server['maintenance']) && !empty($server['maintenance']['active'])) {
            throw new ApiException('Down for maintenance.', 503, [], ['error' => 'maintenance', 'maintenance' => $server['maintenance']]);
        }

        try {
            return $this->stepUp->authorize($operation, ['server' => (string) $server['id']] + $parameters, $repeatable);
        } catch (VerificationRequired $e) {
            throw $e;
        } catch (ApiException $e) {
            throw $e;
        } catch (Exception $e) {
            // Its message may hold the SQL with the values of the challenge.
            if (function_exists('logModuleCall')) {
                logModuleCall('proxmotion', 'verification', $operation, 'The challenge could not be stored or read (' . get_class($e) . ').');
            }

            throw new ApiException($this->lang->get('verify_unavailable'));
        }
    }

    public function client(): ApiClient
    {
        return $this->client;
    }

    public function lang(): Lang
    {
        return $this->lang;
    }

    /**
     * @return array{success: bool, error: string}
     */
    public function testConnection(): array
    {
        $this->client->packages();
        $this->client->servers();

        return ['success' => true, 'error' => ''];
    }

    /**
     * CreateAccount: order the server; installing it runs in Proxmotion. A
     * repeated call for a service that already has a server changes nothing.
     */
    public function create(): string
    {
        $existing = $this->server();

        if ($existing !== null) {
            // A repeated create after an addon could not be granted: try those again.
            if (isset($existing['id'])) {
                $this->afterCreate('grant paid-app addons', function () use ($existing) {
                    $this->syncActiveAddons((string) $existing['id']);
                });
            }

            return 'success';
        }

        $order = new ServerOrder($this->params);
        $payload = $order->payload($this->packageFor($order), $order->domain() === null && $this->locationNamesServers($order->location()));
        $app = $order->app();

        if ($app !== null) {
            // Installed once the server has booted (docs/adr/0016 §5); Proxmotion checks the app and its inputs.
            $payload['app'] = $app;
            $payload['app_inputs'] = (object) $order->appInputs($this->declaredInputs($app, $order->osTemplate()));
        }

        if (isset($payload['root_password'])) {
            $this->client->addSecret((string) $payload['root_password']);
        }

        $task = $this->client->createServer($payload, $this->idempotencyKey('create'));

        if (isset($task['server']['id'])) {
            $serverId = (string) $task['server']['id'];

            // Without a usable WHMCS password, Proxmotion made one: keep it on the service.
            // The server exists from here on: what fails below is logged, never a failed create.
            if (!isset($payload['root_password'])) {
                $this->afterCreate('store the root password', function () use ($serverId) {
                    $this->storePassword($this->client->fetchPassword($serverId));
                });
            }

            // Grant entitlements for paid-app addons activated while the service was still Pending.
            $this->syncActiveAddons($serverId);
        }

        // Named by the location's template (docs/adr/0031): the service's domain follows.
        if (!isset($payload['hostname']) && isset($task['server']['hostname']) && function_exists('localAPI')) {
            localAPI('UpdateClientProduct', ['serviceid' => $this->params['serviceid'], 'domain' => (string) $task['server']['hostname']]);
        }

        return 'success';
    }

    private function syncActiveAddons(string $serverId): void
    {
        $addons = (new ServerOrder($this->params))->paidAppAddons();
        $store = $this->addonsStore();

        if ($addons === [] || $store === null) {
            return;
        }

        foreach ($store->activeAddonIds((int) $this->params['serviceid']) as $serviceAddonId => $addonId) {
            if (isset($addons[$addonId])) {
                $app = $addons[$addonId];
                $this->afterCreate('grant the paid app ' . $app, function () use ($serverId, $app, $addonId, $serviceAddonId) {
                    $this->client->grantEntitlement(
                        $serverId,
                        $app,
                        'whmcs-addon-' . $serviceAddonId,
                        $this->idempotencyKey('entitlement-grant-' . $addonId . '-' . $serviceAddonId)
                    );
                });
            }
        }
    }

    /**
     * A step after the server was created: its failure goes to the activity log
     * (the API call itself is in the module log) instead of failing the create.
     */
    private function afterCreate(string $what, callable $step): void
    {
        try {
            $step();
        } catch (ApiException $e) {
            if (function_exists('logActivity')) {
                logActivity('Proxmotion: could not ' . $what . ' for service #' . $this->params['serviceid'] . ': ' . $e->getMessage(), isset($this->params['userid']) ? (int) $this->params['userid'] : 0);
            }
        }
    }

    /**
     * Whether the location names servers ordered without a hostname (docs/adr/0031).
     */
    private function locationNamesServers(string $location): bool
    {
        foreach ($this->client->locations() as $candidate) {
            if (($candidate['id'] ?? null) === $location) {
                return !empty($candidate['generates_hostnames']);
            }
        }

        return false;
    }

    public function suspend(): string
    {
        $server = $this->requireServer();

        // A server Proxmotion suspended over its traffic quota or a usage limit is suspended again,
        // so that the suspension becomes WHMCS's and Proxmotion never lifts it (docs/adr/0039 §8).
        if ($server['status'] === 'suspended' && empty($server['suspension_cause'])) {
            return 'success';
        }

        $reason = isset($this->params['suspendreason']) && is_scalar($this->params['suspendreason']) && trim((string) $this->params['suspendreason']) !== ''
            ? trim((string) $this->params['suspendreason'])
            : null;
        $this->client->suspend((string) $server['id'], $reason, $this->idempotencyKey('suspend'));

        return 'success';
    }

    public function unsuspend(): string
    {
        $server = $this->requireServer();

        if ($server['status'] === 'active') {
            return 'success';
        }

        $this->client->unsuspend((string) $server['id'], $this->idempotencyKey('unsuspend'));

        return 'success';
    }

    /**
     * TerminateAccount: delete the server. Nothing left to delete is fine.
     */
    public function terminate(): string
    {
        $server = $this->server();

        if ($server === null || $server['status'] === 'terminating') {
            return 'success';
        }

        $this->client->terminate((string) $server['id'], $this->idempotencyKey('terminate'));

        return 'success';
    }

    /**
     * ChangePassword: set the password WHMCS now has for the service.
     */
    public function changePassword(): string
    {
        $password = isset($this->params['password']) && is_scalar($this->params['password']) ? (string) $this->params['password'] : '';

        if (ServerOrder::characters($password) < 12) {
            return $this->lang->get('password_too_short');
        }

        $server = $this->requireActiveServer();
        $this->client->resetPassword((string) $server['id'], $password, $this->authorize('password-change', ['password' => $password]));

        return 'success';
    }

    /**
     * The password change of the client area once its code was entered: WHMCS's
     * own form cannot carry the code, so the service gets the password here.
     */
    public function setPassword(string $password): string
    {
        $this->params['password'] = $password;
        $this->client->addSecret($password);
        $result = $this->changePassword();

        if ($result === 'success') {
            $this->storePassword($password);
        }

        return $result;
    }

    /**
     * ChangePackage (upgrade/downgrade): the new product's package and the
     * configurable options, with the same rules as ordering. CPU and memory
     * take effect at the server's next restart unless the product restarts it.
     */
    public function changePackage(): string
    {
        $server = $this->requireActiveServer();
        $order = new ServerOrder($this->params);
        $payload = $order->changePayload($this->packageFor($order));

        $this->client->changeResources((string) $server['id'], $payload, $this->idempotencyKey('change'));

        return 'success';
    }

    /**
     * The product's package from Proxmotion, when extra_* options need its values.
     *
     * @return array<string, mixed>|null
     */
    private function packageFor(ServerOrder $order): ?array
    {
        if (!$order->needsPackage() || $order->packageId() === null) {
            return null;
        }

        foreach ($this->client->packages() as $candidate) {
            if (($candidate['id'] ?? null) === $order->packageId()) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param string $action start, shutdown, reboot or stop
     */
    public function power(string $action): string
    {
        $server = $this->requireActiveServer();
        $key = $action === 'stop' || $action === 'reboot' ? $this->authorize('power-' . $action, []) : $this->idempotencyKey('power-' . $action);
        $this->client->power((string) $server['id'], $action, $key);

        return 'success';
    }

    /**
     * A one-time console link of the service's server, for a redirect.
     */
    public function consoleUrl(): string
    {
        $server = $this->requireActiveServer();

        return $this->client->consoleLink((string) $server['id']);
    }

    /**
     * A new random root password, stored on the WHMCS service once set.
     */
    public function resetPassword(): string
    {
        $server = $this->requireActiveServer();
        $task = $this->client->resetPassword((string) $server['id'], null, $this->authorize('password-reset', []));

        if ($this->waitFor($task)) {
            $this->storePassword($this->client->fetchPassword((string) $server['id']));
        }

        return 'success';
    }

    /**
     * The input keys an app declares for an order with this OS template, or
     * null when the catalog does not list it (Proxmotion then explains why).
     *
     * @return list<string>|null
     */
    private function declaredInputs(string $app, string $osTemplate): ?array
    {
        foreach ($this->client->orderApps($osTemplate === '' ? null : $osTemplate) as $listed) {
            if (($listed['id'] ?? null) === $app && isset($listed['inputs']) && is_array($listed['inputs'])) {
                $keys = [];

                foreach ($listed['inputs'] as $input) {
                    if (is_array($input) && isset($input['key'])) {
                        $keys[] = (string) $input['key'];
                    }
                }

                return $keys;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $input os_template, ssh_key, app (optional, installed with its defaults), confirm (from the form)
     */
    public function reinstall(array $input): string
    {
        if (empty($input['confirm'])) {
            return $this->lang->get('confirm_required');
        }

        $server = $this->requireActiveServer();
        $sshKey = self::trimmedInput($input, 'ssh_key');
        $osTemplate = self::inputString($input, 'os_template');
        $app = self::trimmedInput($input, 'app');

        $id = (string) $server['id'];

        // The new system keeps the server's keys (docs/adr/0049); a typed key joins them.
        $keys = $sshKey === '' ? null : $this->keysWith($id, $sshKey);
        $this->client->reinstall($id, $osTemplate, $keys, $app === '' ? null : $app, $this->authorize('reinstall', ['os_template' => $osTemplate, 'keys' => $keys, 'app' => $app]));

        return 'success';
    }

    /**
     * The server's keys and one more, for a reinstall. A panel that does not
     * manage keys yet (404) reinstalls with the typed key alone, as before.
     *
     * @return list<string>
     */
    private function keysWith(string $id, string $added): array
    {
        try {
            $current = ClientAreaPresenter::sshKeyList($this->client->sshKeys($id));
        } catch (ApiException $e) {
            if ($e->status() === 404) {
                return [$added];
            }

            throw $e;
        }

        $keys = [];

        foreach ($current as $key) {
            $keys[] = $key['public_key'];
        }

        $keys[] = $added;

        return $keys;
    }

    /**
     * Rename the server; the service's domain in WHMCS follows.
     *
     * @param array<string, mixed> $input hostname, reboot (from the form)
     */
    public function changeHostname(array $input): string
    {
        $server = $this->requireActiveServer();
        $hostname = strtolower(self::trimmedInput($input, 'hostname'));

        if ($hostname === '') {
            return $this->lang->get('hostname_required');
        }

        $this->client->changeHostname((string) $server['id'], $hostname, !empty($input['reboot']), $this->idempotencyKey('hostname'));

        if (function_exists('localAPI')) {
            localAPI('UpdateClientProduct', ['serviceid' => $this->params['serviceid'], 'domain' => $hostname]);
        }

        return 'success';
    }

    /**
     * @param array<string, mixed> $input address, hostname (from the form)
     */
    public function setRdns(array $input): string
    {
        $server = $this->requireActiveServer();
        $hostname = self::trimmedInput($input, 'hostname');

        $this->client->setRdns((string) $server['id'], self::inputString($input, 'address'), $hostname === '' ? null : $hostname, $this->idempotencyKey('rdns'));

        return 'success';
    }

    /**
     * Install an app (docs/adr/0015); empty inputs are left out so the app's defaults apply.
     *
     * @param array<string, mixed> $input app, inputs[key] (from the form)
     */
    public function installApp(array $input): string
    {
        $server = $this->requireActiveServer();
        $app = self::trimmedInput($input, 'app');

        if ($app === '') {
            return $this->lang->get('app_required');
        }

        $this->client->installApp((string) $server['id'], $app, $this->filledInputs($input), $this->idempotencyKey('app'));

        return 'success';
    }

    /**
     * The non-empty inputs[key] values of a form, trimmed.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private function filledInputs(array $input): array
    {
        $values = [];

        foreach (isset($input['inputs']) && is_array($input['inputs']) ? $input['inputs'] : [] as $key => $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                $values[(string) $key] = trim((string) $value);
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $input installation (from the form)
     */
    public function retryApp(array $input): string
    {
        $server = $this->requireActiveServer();
        $installation = self::trimmedInput($input, 'installation');

        if ($installation === '') {
            return $this->lang->get('app_installation_required');
        }

        $this->client->retryApp((string) $server['id'], $installation, $this->idempotencyKey('app-retry'));

        return 'success';
    }

    /**
     * Change the server's firewall (docs/adr/0035). $input "op" says how:
     * "policy" (default_policy), "add" (a rule from the form), "delete", "up" or
     * "down" (index), or "ruleset" (ruleset, mode). Proxmotion takes the
     * whole list of rules, so the current ones are read first.
     *
     * @param array<string, mixed> $input from the form
     */
    public function firewall(array $input): string
    {
        $server = $this->requireActiveServer();
        $id = (string) $server['id'];
        $op = self::inputString($input, 'op');

        if ($op === 'ruleset') {
            $ruleset = self::trimmedInput($input, 'ruleset');

            if ($ruleset === '') {
                return $this->lang->get('firewall_ruleset_required');
            }

            $mode = self::inputString($input, 'mode') === 'append' ? 'append' : 'replace';

            if ($mode === 'replace') {
                $firewall = $this->client->firewall($id);
                $expected = ClientAreaPresenter::firewallStateHash(
                    ClientAreaPresenter::policyOf($firewall),
                    ClientAreaPresenter::firewallRules($firewall)
                );

                if (!$this->matchesStateHash($input, $expected)) {
                    return $this->lang->get('firewall_changed');
                }
            }

            $this->client->applyFirewallRuleset($id, $ruleset, $mode, $this->authorize('firewall', ['ruleset' => $ruleset, 'mode' => $mode]));

            return 'success';
        }

        $firewall = $this->client->firewall($id);
        $policy = ClientAreaPresenter::policyOf($firewall);
        $rules = ClientAreaPresenter::firewallRules($firewall);

        if (!$this->matchesStateHash($input, ClientAreaPresenter::firewallStateHash($policy, $rules))) {
            return $this->lang->get('firewall_changed');
        }

        $index = isset($input['index']) && is_scalar($input['index']) && is_numeric($input['index']) ? (int) $input['index'] : -1;

        // Changes that may lock somebody out need a code; opening something does not.
        $restricts = false;

        if ($op === 'policy') {
            $restricts = self::inputString($input, 'default_policy') === 'drop';
            $policy = self::inputString($input, 'default_policy') === 'drop' ? 'drop' : 'accept';
        } elseif ($op === 'add') {
            $rule = self::ruleFromForm($input);
            $restricts = $rule['action'] === 'drop';
            $rules[] = $rule;
        } elseif ($op === 'delete' && isset($rules[$index])) {
            $restricts = $rules[$index]['action'] !== 'drop';
            array_splice($rules, $index, 1);
        } elseif (($op === 'up' || $op === 'down') && isset($rules[$index])) {
            $other = $op === 'up' ? $index - 1 : $index + 1;

            if (!isset($rules[$other])) {
                return 'success';
            }

            $restricts = $rules[$index]['action'] !== $rules[$other]['action'];
            $moved = $rules[$index];
            $rules[$index] = $rules[$other];
            $rules[$other] = $moved;
        } else {
            return $this->lang->get('firewall_unknown');
        }

        $this->client->updateFirewall($id, $policy, $rules, $restricts ? $this->authorize('firewall', ['policy' => $policy, 'rules' => $rules]) : $this->idempotencyKey('firewall'));

        return 'success';
    }

    /**
     * Add or delete an SSH key of the server (docs/adr/0049). $input "op" is
     * "add" (public_key: one key per line) or "delete" (fingerprint).
     * Proxmotion takes the whole list of keys, so the current ones are read first.
     *
     * @param array<string, mixed> $input from the form
     */
    public function sshKeys(array $input): string
    {
        $server = $this->requireActiveServer();
        $id = (string) $server['id'];
        $op = self::inputString($input, 'op');
        $current = ClientAreaPresenter::sshKeyList($this->client->sshKeys($id));

        if (!$this->matchesStateHash($input, ClientAreaPresenter::sshKeysStateHash($current))) {
            return $this->lang->get('ssh_keys_changed');
        }

        $keys = [];

        foreach ($current as $key) {
            $keys[] = $key['public_key'];
        }

        if ($op === 'add') {
            $added = self::trimmedInput($input, 'public_key');

            if ($added === '') {
                return $this->lang->get('ssh_key_required');
            }

            $keys[] = $added;
        } elseif ($op === 'delete') {
            $fingerprint = self::inputString($input, 'fingerprint');
            $keys = [];

            foreach ($current as $key) {
                if ($key['fingerprint'] !== $fingerprint) {
                    $keys[] = $key['public_key'];
                }
            }

            if (count($keys) === count($current)) {
                return $this->lang->get('ssh_key_unknown');
            }
        } else {
            return $this->lang->get('ssh_key_unknown');
        }

        $this->client->updateSshKeys($id, $keys, $this->authorize('ssh-keys', ['keys' => $keys]));

        return 'success';
    }

    /**
     * Take, roll back to or delete a snapshot (docs/adr/0051); the form's "op" says which.
     *
     * @param array<string, mixed> $input from the form
     */
    public function snapshots(array $input): string
    {
        $op = self::inputString($input, 'op');
        $snapshot = self::trimmedInput($input, 'snapshot');

        if ($op === 'take') {
            $label = self::trimmedInput($input, 'label');
            $this->client->createSnapshot((string) $this->requireActiveServer()['id'], $label, $this->idempotencyKey('snapshot'));
        } elseif ($op === 'rollback' && $snapshot !== '') {
            $this->client->rollbackSnapshot((string) $this->requireActiveServer()['id'], $snapshot, $this->authorize('snapshot-rollback', ['snapshot' => $snapshot]));
        } elseif ($op === 'delete' && $snapshot !== '') {
            $this->client->deleteSnapshot((string) $this->requireServer()['id'], $snapshot, $this->authorize('snapshot-delete', ['snapshot' => $snapshot]));
        } else {
            return $this->lang->get('snapshot_unknown');
        }

        return 'success';
    }

    /**
     * Take, restore, delete or export a backup (docs/adr/0051 §4, 0074); the form's "op" says which.
     *
     * @param array<string, mixed> $input from the form
     */
    public function backups(array $input): string
    {
        $op = self::inputString($input, 'op');
        $backup = self::trimmedInput($input, 'backup');

        if ($op === 'take') {
            $id = (string) $this->requireActiveServer()['id'];
            $current = $this->client->backups($id);
            $replaces = isset($current['replaces']['id']) ? (string) $current['replaces']['id'] : '';

            // Full slots: only the backup the customer was warned about may be deleted for the new one.
            if ($replaces !== '' && $replaces !== self::trimmedInput($input, 'replaces')) {
                return $this->lang->get('backup_replaces_changed');
            }

            $this->client->createBackup($id, self::trimmedInput($input, 'label'), $this->idempotencyKey('backup'));
        } elseif ($op === 'export' && $backup !== '' && self::trimmedInput($input, 'target') !== '') {
            $this->client->exportBackup((string) $this->requireActiveServer()['id'], $backup, self::trimmedInput($input, 'target'), $this->idempotencyKey('backup-export'));
        } elseif ($op === 'restore' && $backup !== '') {
            $this->client->restoreBackup((string) $this->requireActiveServer()['id'], $backup, $this->authorize('backup-restore', ['backup' => $backup]));
        } elseif ($op === 'delete' && $backup !== '') {
            $this->client->deleteBackup((string) $this->requireServer()['id'], $backup, $this->authorize('backup-delete', ['backup' => $backup]));
        } else {
            return $this->lang->get('backup_unknown');
        }

        return 'success';
    }

    /**
     * The single-use link of a backup's download, or of its export (docs/adr/0074).
     *
     * @param array<string, mixed> $input from the form
     */
    public function backupDownloadUrl(array $input): string
    {
        $backup = self::trimmedInput($input, 'backup');

        if ($backup === '') {
            return '';
        }

        $id = (string) $this->requireActiveServer()['id'];
        $export = self::trimmedInput($input, 'export');
        // A link is made anew each time, so a code is good for one.
        $this->authorize('backup-download', ['backup' => $backup, 'export' => $export], false);

        return $this->client->backupDownloadLink($id, $backup, $export);
    }

    /**
     * A new rule from the client area form; Proxmotion validates it.
     *
     * @param array<string, mixed> $input
     * @return array<string, string|null>
     */
    private static function ruleFromForm(array $input): array
    {
        $text = function (string $key) use ($input) {
            $value = self::trimmedInput($input, $key);

            return $value === '' ? null : $value;
        };
        $protocol = in_array($text('protocol'), ['tcp', 'udp', 'icmp', 'any'], true) ? (string) $text('protocol') : 'tcp';

        return [
            'action' => $text('rule_action') === 'drop' ? 'drop' : 'accept',
            'protocol' => $protocol,
            'port' => $protocol !== 'icmp' ? $text('port') : null,
            'source' => $text('source'),
            'comment' => $text('comment'),
        ];
    }

    /**
     * Cancel a running installation, or with a run one of its uninstalls,
     * upgrades or actions (docs/adr/0030). Possible in any server status.
     *
     * @param array<string, mixed> $input installation, run (from the form)
     */
    public function cancelApp(array $input): string
    {
        $server = $this->requireServer();
        $installation = self::trimmedInput($input, 'installation');

        if ($installation === '') {
            return $this->lang->get('app_installation_required');
        }

        $run = self::trimmedInput($input, 'run');

        if ($run === '') {
            $this->client->cancelApp((string) $server['id'], $installation, $this->idempotencyKey('app-cancel'));
        } else {
            $this->client->cancelAppRun((string) $server['id'], $installation, $run, $this->idempotencyKey('app-run-cancel'));
        }

        return 'success';
    }

    /**
     * Uninstall an app (docs/adr/0016): its recipe's uninstall script runs in the server.
     *
     * @param array<string, mixed> $input installation (from the form)
     */
    public function uninstallApp(array $input): string
    {
        $server = $this->requireActiveServer();
        $installation = self::trimmedInput($input, 'installation');

        if ($installation === '') {
            return $this->lang->get('app_installation_required');
        }

        $this->client->uninstallApp((string) $server['id'], $installation, $this->authorize('app-uninstall', ['installation' => $installation]));

        return 'success';
    }

    /**
     * Upgrade an app to its newer version (docs/adr/0016); empty inputs are left out.
     *
     * @param array<string, mixed> $input installation, inputs[key] (from the form)
     */
    public function upgradeApp(array $input): string
    {
        $server = $this->requireActiveServer();
        $installation = self::trimmedInput($input, 'installation');

        if ($installation === '') {
            return $this->lang->get('app_installation_required');
        }

        $inputs = $this->filledInputs($input);
        $this->client->upgradeApp((string) $server['id'], $installation, $inputs, $this->authorize('app-upgrade', ['installation' => $installation, 'inputs' => $inputs]));

        return 'success';
    }

    /**
     * Run an action of an installed app (e.g. add a VPN client); empty inputs are left out.
     *
     * @param array<string, mixed> $input installation, app_action, inputs[key] (from the form)
     */
    public function runAppAction(array $input): string
    {
        $server = $this->requireActiveServer();
        $installation = self::trimmedInput($input, 'installation');

        if ($installation === '') {
            return $this->lang->get('app_installation_required');
        }

        $action = self::trimmedInput($input, 'app_action');

        if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $action) !== 1) {
            return $this->lang->get('app_action_required');
        }

        $inputs = $this->filledInputs($input);
        // Proxmotion's API does not say which actions destroy or change access, so all of them count.
        $this->client->runAppAction((string) $server['id'], $installation, $action, $inputs, $this->authorize('app-action', ['installation' => $installation, 'action' => $action, 'inputs' => $inputs]));

        return 'success';
    }

    /**
     * A file output of an installed app, or of one of its action runs when
     * $run is given, fetched from Proxmotion when asked for (never stored in WHMCS).
     *
     * @return array{filename: string, content: string}|null
     */
    public function appFile(string $installation, string $output, string $run = ''): ?array
    {
        $installation = trim($installation);
        $output = trim($output);
        $run = trim($run);

        if ($installation === '' || $output === '') {
            return null;
        }

        $server = $this->requireServer();
        $data = $run === ''
            ? $this->client->installation((string) $server['id'], $installation)
            : $this->client->appRun((string) $server['id'], $installation, $run);

        foreach (isset($data['outputs']) && is_array($data['outputs']) ? $data['outputs'] : [] as $item) {
            if (is_array($item) && ($item['key'] ?? null) === $output && isset($item['content_base64'], $item['filename']) && is_string($item['content_base64'])) {
                $content = base64_decode($item['content_base64'], true);
                $filename = ltrim((string) preg_replace('/[^A-Za-z0-9._-]/', '', (string) $item['filename']), '.');

                return $content === false ? null : [
                    'filename' => $filename !== '' ? $filename : 'download',
                    'content' => $content,
                ];
            }
        }

        return null;
    }

    /**
     * UsageUpdate (WHMCS's daily cron, once per WHMCS server): the counted
     * traffic of the current period (docs/adr/0039) and the quota of every
     * server of the billing system, written to its WHMCS service in MB.
     */
    public function usageUpdate(UsageStore $store): string
    {
        $serverId = isset($this->params['serverid']) ? (int) $this->params['serverid'] : 0;

        if ($serverId <= 0) {
            return 'The WHMCS server of the usage update is not known.';
        }

        foreach ($this->client->allServers() as $server) {
            $serviceId = isset($server['external_id']) ? (string) $server['external_id'] : '';

            if (($server['status'] ?? null) === 'terminated' || preg_match('/^[1-9][0-9]{0,18}$/', $serviceId) !== 1 || !isset($server['traffic']) || !is_array($server['traffic'])) {
                continue;
            }

            $quota = isset($server['resources']['traffic_bytes']) ? (int) $server['resources']['traffic_bytes'] : 0;

            $store->updateBandwidth(
                $serverId,
                (int) $serviceId,
                self::megabytes(isset($server['traffic']['counted_bytes']) ? (int) $server['traffic']['counted_bytes'] : 0),
                $quota > 0 ? max(1, self::megabytes($quota)) : 0
            );
        }

        return 'success';
    }

    private static function megabytes(int $bytes): int
    {
        return (int) round(max(0, $bytes) / 1000000);
    }

    /**
     * The client area overview: server details and actions, and the usage
     * history over $range (day, week, month or year; docs/adr/0050).
     *
     * @return array<string, mixed>
     */
    public function clientArea(string $range = 'day'): array
    {
        $vars = [
            'lang' => $this->lang->all(),
            'server' => null,
            'error' => null,
            'maintenance' => null,
            'verification' => null,
            'usage' => null,
            'osTemplates' => [],
            'apps' => [],
            'reinstallApps' => [],
            'addonsUrl' => $this->presenter->addonsUrl(),
            'installations' => [],
            'appsBusy' => false,
            'firewall' => null,
            'sshKeys' => null,
            'snapshots' => null,
            'backups' => null,
        ];

        try {
            $found = $this->server();

            if ($found === null) {
                $vars['error'] = $this->lang->get('not_found');
            } else {
                $server = $this->client->server((string) $found['id']);

                if (!empty($server['root_password_available'])) {
                    try {
                        $this->storePassword($this->client->fetchPassword((string) $server['id']));
                    } catch (ApiException $e) {
                        // A password endpoint failure never blanks the rest of the overview.
                    }
                }

                $vars['server'] = $this->presenter->present($server);

                if (isset($server['maintenance']) && is_array($server['maintenance']) && !empty($server['maintenance']['active'])) {
                    $vars['maintenance'] = $this->presenter->presentMaintenance($server['maintenance']);
                }

                if ($server['status'] === 'active') {
                    $this->fillActiveClientArea($vars, (string) $server['id'], $range);
                } elseif ($server['status'] === 'suspended') {
                    $usage = $this->client->getMany([
                        'usage' => '/servers/' . rawurlencode((string) $server['id']) . '/usage?' . http_build_query(['range' => in_array($range, ['day', 'week', 'month', 'year'], true) ? $range : 'day']),
                    ]);
                    $vars['usage'] = $this->usageFrom($usage['usage'], $range);
                }
            }
        } catch (ApiException $e) {
            // The panel itself is down for maintenance: the notice says so instead of an error.
            $maintenance = $e->maintenance();

            if ($maintenance !== null) {
                $vars['maintenance'] = $this->presenter->presentMaintenance($maintenance);
            } else {
                $vars['error'] = $this->lang->get('unavailable');
            }
        }

        return [
            'tabOverviewReplacementTemplate' => 'templates/overview.tpl',
            'templateVariables' => ['pmx' => $vars],
        ];
    }

    /**
     * What a customer reads when an action was refused. Not the administrators'
     * message: WHMCS's templates may print the result of an action unescaped,
     * and the overview shows that message anyway.
     */
    public function customerMessage(ApiException $e): string
    {
        $maintenance = $e->maintenance();

        if ($maintenance !== null) {
            return $this->presenter->presentMaintenance($maintenance)['notice'];
        }

        // Refusals whose message is only their code, or that need our words.
        $known = ['backup_slots_full', 'backup_pinned', 'backup_export_unavailable', 'backup_export_not_ready', 'too_many_requests'];

        return in_array($e->error(), $known, true) ? $this->lang->get($e->error()) : $e->describe();
    }

    /**
     * Fetch independent active-server endpoints concurrently and populate $vars.
     *
     * @param array<string, mixed> $vars
     */
    private function fillActiveClientArea(array &$vars, string $id, string $range): void
    {
        $encodedId = rawurlencode($id);
        $validRange = in_array($range, ['day', 'week', 'month', 'year'], true) ? $range : 'day';
        $responses = $this->client->getMany([
            'osTemplates' => '/os-templates?server=' . $encodedId,
            'installations' => '/servers/' . $encodedId . '/apps',
            'apps' => '/apps?server=' . $encodedId,
            'firewall' => '/servers/' . $encodedId . '/firewall',
            'sshKeys' => '/servers/' . $encodedId . '/ssh-keys',
            'snapshots' => '/servers/' . $encodedId . '/snapshots',
            'backups' => '/servers/' . $encodedId . '/backups',
            'usage' => '/servers/' . $encodedId . '/usage?' . http_build_query(['range' => $validRange]),
        ]);

        foreach ($responses as $response) {
            // Reads only fail this way when the panel went down after the server was read.
            if ($response instanceof ApiException && $response->maintenance() !== null) {
                $vars['maintenance'] = $this->presenter->presentMaintenance($response->maintenance());
            }
        }

        $vars['osTemplates'] = self::listPayload($responses['osTemplates']);
        $vars['apps'] = array_map([$this->presenter, 'presentApp'], self::listPayload($responses['apps']));

        $wave2 = [];

        if ($vars['osTemplates'] !== []) {
            $wave2['orderApps'] = '/apps?mode=order&server=' . $encodedId;
        }

        $firewallPayload = $responses['firewall'];

        if (is_array($firewallPayload) && isset($firewallPayload['data']) && is_array($firewallPayload['data'])) {
            $wave2['rulesets'] = '/firewall-rulesets';
        }

        $rawInstallations = self::listPayload($responses['installations']);

        foreach ($rawInstallations as $index => $installation) {
            if (($installation['status'] ?? null) !== 'removed' && isset($installation['id'])) {
                $wave2['run_' . $index] = '/servers/' . $encodedId . '/apps/' . rawurlencode((string) $installation['id']) . '/runs';
            }
        }

        $backups = is_array($responses['backups']) && isset($responses['backups']['data']) && is_array($responses['backups']['data']) ? $responses['backups']['data'] : null;
        $exportsOf = [];

        // One read per backup, so only with somewhere to copy to and for the newest ones.
        if ($backups !== null && !empty($backups['export_targets']) && isset($backups['backups']) && is_array($backups['backups'])) {
            foreach (array_slice($backups['backups'], -self::BACKUPS_WITH_EXPORTS) as $index => $backup) {
                if (is_array($backup) && isset($backup['id'])) {
                    $exportsOf['exports_' . $index] = (string) $backup['id'];
                    $wave2['exports_' . $index] = '/servers/' . $encodedId . '/backups/' . rawurlencode((string) $backup['id']) . '/exports';
                }
            }
        }

        $wave2Responses = $wave2 === [] ? [] : $this->client->getMany($wave2);

        if (isset($wave2Responses['orderApps'])) {
            $vars['reinstallApps'] = $this->presenter->presentOrderApps(self::listPayload($wave2Responses['orderApps']));
        }

        foreach ($rawInstallations as $index => $installation) {
            $runs = isset($wave2Responses['run_' . $index]) ? self::listPayload($wave2Responses['run_' . $index]) : [];
            $vars['installations'][] = $this->presenter->presentInstallation($installation, $runs);
        }

        $vars['appsBusy'] = count(array_filter($vars['installations'], function (array $installation) {
            return $installation['busy'];
        })) > 0;

        if (is_array($firewallPayload) && isset($firewallPayload['data']) && is_array($firewallPayload['data'])) {
            $rulesets = isset($wave2Responses['rulesets']) ? self::listPayload($wave2Responses['rulesets']) : [];
            $vars['firewall'] = $this->presenter->presentFirewall($firewallPayload['data'], $rulesets);
        }

        if (is_array($responses['sshKeys']) && isset($responses['sshKeys']['data']) && is_array($responses['sshKeys']['data'])) {
            $vars['sshKeys'] = $this->presenter->presentSshKeysData($responses['sshKeys']['data']);
        }

        if (is_array($responses['snapshots']) && isset($responses['snapshots']['data']) && is_array($responses['snapshots']['data'])) {
            $vars['snapshots'] = $this->presenter->presentSnapshotsData($responses['snapshots']['data']);
        }

        if ($backups !== null) {
            $exports = [];

            foreach ($exportsOf as $key => $backupId) {
                $exports[$backupId] = self::listPayload($wave2Responses[$key]);
            }

            $vars['backups'] = $this->presenter->presentBackupsData($backups, $exports);
        }

        $vars['usage'] = $this->usageFrom($responses['usage'], $validRange);
    }

    /**
     * @param array<string, mixed>|ApiException $response
     * @return list<array<string, mixed>>
     */
    private static function listPayload($response): array
    {
        if (!is_array($response) || !isset($response['data']) || !is_array($response['data'])) {
            return [];
        }

        $items = [];

        foreach ($response['data'] as $item) {
            if (is_array($item)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @param array<string, mixed>|ApiException $response
     * @return array<string, mixed>|null
     */
    private function usageFrom($response, string $range): ?array
    {
        if (!is_array($response) || !isset($response['data']) || !is_array($response['data'])) {
            return null;
        }

        return $this->presenter->presentUsageData($response['data'], $range);
    }

    /**
     * AdminServicesTabFields: a link to the server in Proxmotion, its status
     * and addresses, read-only. Never throws so saving the service still works.
     *
     * @return array<string, string>
     */
    public function adminServiceFields(): array
    {
        try {
            $found = $this->server();
        } catch (ApiException $e) {
            return ['Proxmotion' => htmlspecialchars($e->describe(), ENT_QUOTES, 'UTF-8')];
        }

        if ($found === null) {
            return ['Proxmotion' => 'No server for this service.'];
        }

        try {
            $server = $this->client->server((string) $found['id']);
        } catch (ApiException $e) {
            return ['Proxmotion' => htmlspecialchars($e->describe(), ENT_QUOTES, 'UTF-8')];
        }

        $url = self::baseUrl($this->params) . '/admin/servers/' . rawurlencode((string) $server['id']);
        $addresses = [];

        foreach (ClientAreaPresenter::addressesOf($server) as $address) {
            $addresses[] = htmlspecialchars($address['address'] . ($address['ptr'] !== null ? ' (' . $address['ptr'] . ')' : ''), ENT_QUOTES, 'UTF-8');
        }

        $fields = [
            'Proxmotion server' => '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . htmlspecialchars((string) $server['hostname'], ENT_QUOTES, 'UTF-8') . '</a>',
            'Server status' => htmlspecialchars((string) $server['status'] . (isset($server['power_state']) ? ' (' . $server['power_state'] . ')' : ''), ENT_QUOTES, 'UTF-8'),
            'IP addresses' => $addresses === [] ? '—' : implode('<br>', $addresses),
        ];

        if (!empty($server['suspension_cause'])) {
            $fields['Server status'] .= '<br>' . htmlspecialchars('Suspended by Proxmotion (' . $server['suspension_cause'] . ')' . (isset($server['suspension_reason']) && is_string($server['suspension_reason']) ? ': ' . $server['suspension_reason'] : ''), ENT_QUOTES, 'UTF-8');
        }

        $traffic = $this->presenter->presentTraffic($server, Lang::load('english'));

        if ($traffic !== null) {
            $fields['Traffic this period'] = htmlspecialchars($traffic['summary'] . ' — ' . $traffic['details'], ENT_QUOTES, 'UTF-8');
        }

        return $fields;
    }

    /**
     * @return string|null the app, or null when the addon is not a paid app
     */
    public function grantAddon(int $addonId, int $serviceAddonId): ?string
    {
        $addons = (new ServerOrder($this->params))->paidAppAddons();

        if (!isset($addons[$addonId])) {
            return null;
        }

        $this->client->grantEntitlement((string) $this->requireServer()['id'], $addons[$addonId], 'whmcs-addon-' . $serviceAddonId, $this->idempotencyKey('entitlement-grant-' . $addonId));

        return $addons[$addonId];
    }

    /**
     * @return string|null the revoked app, or null when unmapped or kept by another active addon
     */
    public function revokeAddon(int $addonId, int $serviceAddonId = 0): ?string
    {
        $addons = (new ServerOrder($this->params))->paidAppAddons();

        if (!isset($addons[$addonId])) {
            return null;
        }

        $app = $addons[$addonId];
        $store = $this->addonsStore();

        if ($store !== null) {
            foreach ($store->activeAddonIds((int) $this->params['serviceid'], $serviceAddonId) as $activeAddonId) {
                if (isset($addons[$activeAddonId]) && $addons[$activeAddonId] === $app) {
                    return null;
                }
            }
        }

        $server = $this->server();

        // Without a server (terminated) there is nothing left to revoke.
        if ($server !== null) {
            $this->client->revokeEntitlement((string) $server['id'], $app, $this->idempotencyKey('entitlement-revoke-' . $addonId));
        }

        return $app;
    }

    private function addonsStore(): ?ServiceStore
    {
        if ($this->serviceStore !== null) {
            return $this->serviceStore;
        }

        if (class_exists('WHMCS\\Database\\Capsule')) {
            $this->serviceStore = new WhmcsServiceStore();
        }

        return $this->serviceStore;
    }

    /**
     * The service's live server (not terminated), looked up once per call.
     *
     * @return array<string, mixed>|null
     */
    public function server(): ?array
    {
        if ($this->server === false) {
            $this->server = $this->client->findServer((string) $this->params['serviceid']);
        }

        return $this->server;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireServer(): array
    {
        $server = $this->server();

        if ($server === null) {
            throw new ApiException($this->lang->get('not_found'));
        }

        return $server;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireActiveServer(): array
    {
        $server = $this->requireServer();

        if ($server['status'] !== 'active') {
            throw new ApiException($this->lang->get('not_active'));
        }

        return $server;
    }

    /**
     * Poll a task until it ends (at most RESET_WAIT_SECONDS). True when it succeeded;
     * throws when the task finished as failed so the caller never reports success.
     *
     * @param array<string, mixed> $task
     * @throws ApiException
     */
    private function waitFor(array $task): bool
    {
        $waited = 0;

        while (isset($task['status']) && ($task['status'] === 'queued' || $task['status'] === 'running')) {
            if ($waited >= self::RESET_WAIT_SECONDS) {
                return false;
            }

            call_user_func($this->sleep, 2);
            $waited += 2;
            $task = $this->client->task((string) $task['id']);
        }

        if (isset($task['status']) && $task['status'] === 'failed') {
            $message = isset($task['error']) && is_string($task['error']) && $task['error'] !== ''
                ? $task['error']
                : 'The task failed in Proxmotion.';

            throw new ApiException($message, 422);
        }

        return isset($task['status']) && $task['status'] === 'succeeded';
    }

    private function storePassword(?string $password): void
    {
        if ($password === null || !function_exists('localAPI')) {
            return;
        }

        localAPI('UpdateClientProduct', ['serviceid' => $this->params['serviceid'], 'servicepassword' => $password]);
    }

    private function idempotencyKey(string $operation): string
    {
        return 'whmcs-' . $this->params['serviceid'] . '-' . $operation . '-' . bin2hex(random_bytes(8));
    }

    /**
     * @param array<string, mixed> $input
     */
    private function matchesStateHash(array $input, string $expected): bool
    {
        $provided = self::inputString($input, 'state_hash');

        return $provided !== '' && hash_equals($expected, $provided);
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function inputString(array $input, string $key): string
    {
        return isset($input[$key]) && is_scalar($input[$key]) ? (string) $input[$key] : '';
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function trimmedInput(array $input, string $key): string
    {
        return trim(self::inputString($input, $key));
    }

    public static function bitRate(float $bytesPerSecond): string
    {
        return ClientAreaPresenter::bitRate($bytesPerSecond);
    }

    public static function bytes(int $bytes): string
    {
        return ClientAreaPresenter::bytes($bytes);
    }

    public static function size(int $mib): string
    {
        return ClientAreaPresenter::size($mib);
    }
}
