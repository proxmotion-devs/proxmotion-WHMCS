<?php

namespace Proxmotion\Whmcs;

/**
 * Everything the WHMCS module does for one service. proxmotion.php only
 * forwards WHMCS's calls here. Business logic stays in Proxmotion: this
 * class maps WHMCS services onto API calls and back.
 */
class Module
{
    /** Waits for a password reset to finish before showing the new password. */
    const RESET_WAIT_SECONDS = 20;

    /** @var array<string, mixed> */
    private $params;

    /** @var ApiClient */
    private $client;

    /** @var Lang */
    private $lang;

    /** @var callable(int): void */
    private $sleep;

    /** @var array<string, mixed>|null|false false: not looked up yet */
    private $server = false;

    /**
     * @param array<string, mixed> $params
     * @param callable(int): void|null $sleep
     */
    public function __construct(array $params, ApiClient $client, ?callable $sleep = null)
    {
        $this->params = $params;
        $this->client = $client;
        $this->lang = Lang::forParams($params);
        $this->sleep = $sleep !== null ? $sleep : static function ($seconds) {
            sleep($seconds);
        };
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
        $host = preg_replace('#^https?://#i', '', rtrim($host, '/'));
        $secure = !isset($params['serversecure']) || !in_array($params['serversecure'], ['', false, 0, '0', 'off'], true);
        $scheme = $secure ? 'https' : 'http';
        $port = isset($params['serverport']) ? (int) $params['serverport'] : 0;
        $defaultPort = $secure ? 443 : 80;

        if (strpos((string) $host, ':') === false && $port > 0 && $port !== $defaultPort) {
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
        if ($this->server() !== null) {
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

        // Without a usable WHMCS password, Proxmotion made one: keep it on the service.
        if (!isset($payload['root_password']) && isset($task['server']['id'])) {
            $this->storePassword($this->client->fetchPassword((string) $task['server']['id']));
        }

        // Named by the location's template (docs/adr/0031): the service's domain follows.
        if (!isset($payload['hostname']) && isset($task['server']['hostname']) && function_exists('localAPI')) {
            localAPI('UpdateClientProduct', ['serviceid' => $this->params['serviceid'], 'domain' => (string) $task['server']['hostname']]);
        }

        return 'success';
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

        $reason = isset($this->params['suspendreason']) && trim((string) $this->params['suspendreason']) !== '' ? trim((string) $this->params['suspendreason']) : null;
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
        $password = isset($this->params['password']) ? (string) $this->params['password'] : '';

        if (strlen($password) < 12) {
            return $this->lang->get('password_too_short');
        }

        $server = $this->requireActiveServer();
        $this->client->resetPassword((string) $server['id'], $password, $this->idempotencyKey('password'));

        return 'success';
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
        $this->client->power((string) $server['id'], $action, $this->idempotencyKey('power-' . $action));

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
        $task = $this->client->resetPassword((string) $server['id'], null, $this->idempotencyKey('password'));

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
            if (isset($listed['id']) && $listed['id'] === $app) {
                $keys = [];

                foreach (isset($listed['inputs']) && is_array($listed['inputs']) ? $listed['inputs'] : [] as $input) {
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
        $sshKey = isset($input['ssh_key']) ? trim((string) $input['ssh_key']) : '';
        $osTemplate = isset($input['os_template']) ? (string) $input['os_template'] : '';
        $app = isset($input['app']) ? trim((string) $input['app']) : '';

        $id = (string) $server['id'];

        // The new system keeps the server's keys (docs/adr/0049); a typed key joins them.
        $this->client->reinstall($id, $osTemplate, $sshKey === '' ? null : $this->keysWith($id, $sshKey), $app === '' ? null : $app, $this->idempotencyKey('reinstall'));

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
            $current = self::sshKeyList($this->client->sshKeys($id));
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
        $hostname = isset($input['hostname']) ? strtolower(trim((string) $input['hostname'])) : '';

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
        $hostname = isset($input['hostname']) ? trim((string) $input['hostname']) : '';

        $this->client->setRdns((string) $server['id'], isset($input['address']) ? (string) $input['address'] : '', $hostname === '' ? null : $hostname, $this->idempotencyKey('rdns'));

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
        $app = isset($input['app']) ? trim((string) $input['app']) : '';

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
        $this->client->retryApp((string) $server['id'], isset($input['installation']) ? (string) $input['installation'] : '', $this->idempotencyKey('app-retry'));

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
        $op = isset($input['op']) ? (string) $input['op'] : '';

        if ($op === 'ruleset') {
            $ruleset = isset($input['ruleset']) ? trim((string) $input['ruleset']) : '';

            if ($ruleset === '') {
                return $this->lang->get('firewall_ruleset_required');
            }

            $mode = isset($input['mode']) && $input['mode'] === 'append' ? 'append' : 'replace';
            $this->client->applyFirewallRuleset($id, $ruleset, $mode, $this->idempotencyKey('firewall-ruleset'));

            return 'success';
        }

        $firewall = $this->client->firewall($id);
        $policy = self::policyOf($firewall);
        $rules = self::firewallRules($firewall);

        if (isset($input['state_hash']) && is_string($input['state_hash']) && $input['state_hash'] !== ''
            && !hash_equals(self::firewallStateHash($policy, $rules), $input['state_hash'])) {
            return $this->lang->get('firewall_changed');
        }

        $index = isset($input['index']) && is_numeric($input['index']) ? (int) $input['index'] : -1;

        if ($op === 'policy') {
            $policy = isset($input['default_policy']) && $input['default_policy'] === 'drop' ? 'drop' : 'accept';
        } elseif ($op === 'add') {
            $rules[] = self::ruleFromForm($input);
        } elseif ($op === 'delete' && isset($rules[$index])) {
            array_splice($rules, $index, 1);
        } elseif (($op === 'up' || $op === 'down') && isset($rules[$index])) {
            $other = $op === 'up' ? $index - 1 : $index + 1;

            if (!isset($rules[$other])) {
                return 'success';
            }

            $moved = $rules[$index];
            $rules[$index] = $rules[$other];
            $rules[$other] = $moved;
        } else {
            return $this->lang->get('firewall_unknown');
        }

        $this->client->updateFirewall($id, $policy, $rules, $this->idempotencyKey('firewall'));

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
        $op = isset($input['op']) ? (string) $input['op'] : '';
        $current = self::sshKeyList($this->client->sshKeys($id));

        if (isset($input['state_hash']) && is_string($input['state_hash']) && $input['state_hash'] !== ''
            && !hash_equals(self::sshKeysStateHash($current), $input['state_hash'])) {
            return $this->lang->get('ssh_keys_changed');
        }

        $keys = [];

        foreach ($current as $key) {
            $keys[] = $key['public_key'];
        }

        if ($op === 'add') {
            $added = isset($input['public_key']) ? trim((string) $input['public_key']) : '';

            if ($added === '') {
                return $this->lang->get('ssh_key_required');
            }

            $keys[] = $added;
        } elseif ($op === 'delete') {
            $fingerprint = isset($input['fingerprint']) ? (string) $input['fingerprint'] : '';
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

        $this->client->updateSshKeys($id, $keys, $this->idempotencyKey('ssh-keys'));

        return 'success';
    }

    /**
     * Take, roll back to or delete a snapshot (docs/adr/0051); the form's
     * "op" says which. Proxmotion checks the server's state and slots and
     * answers with the reason when it refuses.
     *
     * @param array<string, mixed> $input from the form
     */
    public function snapshots(array $input): string
    {
        $op = isset($input['op']) ? (string) $input['op'] : '';
        $snapshot = isset($input['snapshot']) ? (string) $input['snapshot'] : '';

        if ($op === 'take') {
            $label = isset($input['label']) ? trim((string) $input['label']) : '';
            $this->client->createSnapshot((string) $this->requireActiveServer()['id'], $label, $this->idempotencyKey('snapshot'));
        } elseif ($op === 'rollback' && $snapshot !== '') {
            $this->client->rollbackSnapshot((string) $this->requireActiveServer()['id'], $snapshot, $this->idempotencyKey('snapshot-rollback'));
        } elseif ($op === 'delete' && $snapshot !== '') {
            $this->client->deleteSnapshot((string) $this->requireServer()['id'], $snapshot, $this->idempotencyKey('snapshot-delete'));
        } else {
            return $this->lang->get('snapshot_unknown');
        }

        return 'success';
    }

    /**
     * Take, restore or delete a backup (docs/adr/0051 §4); the form's "op"
     * says which. Proxmotion checks the server's state, slots and backup
     * storage and answers with the reason when it refuses.
     *
     * @param array<string, mixed> $input from the form
     */
    public function backups(array $input): string
    {
        $op = isset($input['op']) ? (string) $input['op'] : '';
        $backup = isset($input['backup']) ? (string) $input['backup'] : '';

        if ($op === 'take') {
            $label = isset($input['label']) ? trim((string) $input['label']) : '';
            $this->client->createBackup((string) $this->requireActiveServer()['id'], $label, $this->idempotencyKey('backup'));
        } elseif ($op === 'restore' && $backup !== '') {
            $this->client->restoreBackup((string) $this->requireActiveServer()['id'], $backup, $this->idempotencyKey('backup-restore'));
        } elseif ($op === 'delete' && $backup !== '') {
            $this->client->deleteBackup((string) $this->requireServer()['id'], $backup, $this->idempotencyKey('backup-delete'));
        } else {
            return $this->lang->get('backup_unknown');
        }

        return 'success';
    }

    /**
     * The keys of GET /servers/{id}/ssh-keys.
     *
     * @param array<string, mixed> $data
     * @return list<array{type: string, fingerprint: string, comment: string, public_key: string}>
     */
    private static function sshKeyList(array $data): array
    {
        $keys = [];

        foreach (isset($data['ssh_keys']) && is_array($data['ssh_keys']) ? $data['ssh_keys'] : [] as $key) {
            if (is_array($key) && isset($key['public_key'], $key['fingerprint'])) {
                $keys[] = [
                    'type' => isset($key['type']) ? (string) $key['type'] : '',
                    'fingerprint' => (string) $key['fingerprint'],
                    'comment' => isset($key['comment']) ? (string) $key['comment'] : '',
                    'public_key' => (string) $key['public_key'],
                ];
            }
        }

        return $keys;
    }

    /**
     * What happens to incoming traffic no rule matches: "accept" or "drop".
     *
     * @param array<string, mixed> $firewall
     */
    private static function policyOf(array $firewall): string
    {
        return isset($firewall['default_policy']) && $firewall['default_policy'] === 'drop' ? 'drop' : 'accept';
    }

    /**
     * The rules of a firewall as Proxmotion takes them back.
     *
     * @param array<string, mixed> $firewall
     * @return list<array<string, string|null>>
     */
    private static function firewallRules(array $firewall): array
    {
        $rules = [];

        foreach (isset($firewall['rules']) && is_array($firewall['rules']) ? $firewall['rules'] : [] as $rule) {
            if (!is_array($rule)) {
                continue;
            }

            $rules[] = [
                'action' => isset($rule['action']) ? (string) $rule['action'] : 'accept',
                'protocol' => isset($rule['protocol']) ? (string) $rule['protocol'] : 'tcp',
                'port' => isset($rule['port']) && $rule['port'] !== '' ? (string) $rule['port'] : null,
                'source' => isset($rule['source']) && $rule['source'] !== '' ? (string) $rule['source'] : null,
                'comment' => isset($rule['comment']) && $rule['comment'] !== '' ? (string) $rule['comment'] : null,
            ];
        }

        return $rules;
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
            $value = isset($input[$key]) ? trim((string) $input[$key]) : '';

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
     * upgrades or actions (docs/adr/0030). Possible in any server status: it
     * only stops a script.
     *
     * @param array<string, mixed> $input installation, run (from the form)
     */
    public function cancelApp(array $input): string
    {
        $server = $this->requireServer();
        $installation = isset($input['installation']) ? (string) $input['installation'] : '';
        $run = isset($input['run']) ? trim((string) $input['run']) : '';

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
        $this->client->uninstallApp((string) $server['id'], isset($input['installation']) ? (string) $input['installation'] : '', $this->idempotencyKey('app-uninstall'));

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
        $this->client->upgradeApp(
            (string) $server['id'],
            isset($input['installation']) ? (string) $input['installation'] : '',
            $this->filledInputs($input),
            $this->idempotencyKey('app-upgrade')
        );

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
        $action = isset($input['app_action']) ? trim((string) $input['app_action']) : '';

        if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $action) !== 1) {
            return $this->lang->get('app_action_required');
        }

        $this->client->runAppAction(
            (string) $server['id'],
            isset($input['installation']) ? (string) $input['installation'] : '',
            $action,
            $this->filledInputs($input),
            $this->idempotencyKey('app-action')
        );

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
     * Disk usage is not known to Proxmotion and left alone.
     */
    public function usageUpdate(UsageStore $store): string
    {
        $serverId = isset($this->params['serverid']) ? (int) $this->params['serverid'] : 0;

        if ($serverId <= 0) {
            return 'The WHMCS server of the usage update is not known.';
        }

        foreach ($this->client->allServers() as $server) {
            $serviceId = isset($server['external_id']) ? (string) $server['external_id'] : '';

            // A terminated server of a service may sit next to its live one; other billing systems' ids are not numbers.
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

    /**
     * Bytes as whole MB for WHMCS's usage statistics, decimal like
     * Proxmotion's traffic (a 100 GB quota is 100000 MB).
     */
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
            'usage' => null,
            'osTemplates' => [],
            'apps' => [],
            'reinstallApps' => [],
            'addonsUrl' => $this->addonsUrl(),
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
                    $this->storePassword($this->client->fetchPassword((string) $server['id']));
                }

                $vars['server'] = $this->present($server);

                if ($server['status'] === 'active') {
                    $id = (string) $server['id'];

                    // Optional sections degrade independently so one missing scope or endpoint never blanks the overview.
                    try {
                        // Only the templates this server's package allows (docs/adr/0040).
                        $vars['osTemplates'] = $this->client->osTemplates($id);
                    } catch (ApiException $e) {
                        $vars['osTemplates'] = [];
                    }

                    try {
                        foreach ($this->client->installations($id) as $installation) {
                            // Uninstalls and actions with their outputs (docs/adr/0016), fetched now like the install outputs.
                            try {
                                $runs = ($installation['status'] ?? null) === 'removed' ? [] : $this->client->appRuns($id, (string) $installation['id']);
                            } catch (ApiException $e) {
                                $runs = [];
                            }

                            $vars['installations'][] = $this->presentInstallation($installation, $runs);
                        }
                    } catch (ApiException $e) {
                        $vars['installations'] = [];
                    }

                    try {
                        $vars['apps'] = array_map([$this, 'presentApp'], $this->client->apps($id));
                    } catch (ApiException $e) {
                        $vars['apps'] = [];
                    }

                    $vars['reinstallApps'] = $vars['osTemplates'] === [] ? [] : $this->reinstallApps($id);
                    $vars['appsBusy'] = count(array_filter($vars['installations'], function (array $installation) {
                        return $installation['busy'];
                    })) > 0;

                    try {
                        $firewall = $this->client->firewall($id);
                        $rulesets = [];

                        try {
                            $rulesets = $this->client->firewallRulesets();
                        } catch (ApiException $e) {
                            $rulesets = [];
                        }

                        $vars['firewall'] = $this->presentFirewall($firewall, $rulesets);
                    } catch (ApiException $e) {
                        $vars['firewall'] = null;
                    }

                    $vars['sshKeys'] = $this->presentSshKeys($id);
                    $vars['snapshots'] = $this->presentSnapshots($id);
                    $vars['backups'] = $this->presentBackups($id);
                }

                if ($server['status'] === 'active' || $server['status'] === 'suspended') {
                    $vars['usage'] = $this->presentUsage((string) $server['id'], $range);
                }
            }
        } catch (ApiException $e) {
            $vars['error'] = $this->lang->get('unavailable');
        }

        return [
            'tabOverviewReplacementTemplate' => 'templates/overview.tpl',
            'templateVariables' => ['pmx' => $vars],
        ];
    }

    /**
     * Fields on the service page of the WHMCS admin area (English).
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

        $server = $this->client->server((string) $found['id']);
        $url = self::baseUrl($this->params) . '/admin/servers/' . rawurlencode((string) $server['id']);
        $addresses = [];

        foreach ($this->addressesOf($server) as $address) {
            $addresses[] = htmlspecialchars($address['address'] . ($address['ptr'] !== null ? ' (' . $address['ptr'] . ')' : ''), ENT_QUOTES, 'UTF-8');
        }

        $fields = [
            'Proxmotion server' => '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . htmlspecialchars((string) $server['hostname'], ENT_QUOTES, 'UTF-8') . '</a>',
            'Server status' => htmlspecialchars((string) $server['status'] . (isset($server['power_state']) ? ' (' . $server['power_state'] . ')' : ''), ENT_QUOTES, 'UTF-8'),
            'IP addresses' => $addresses === [] ? '—' : implode('<br>', $addresses),
        ];

        // Suspended by Proxmotion over its traffic quota or a usage limit (docs/adr/0039).
        if (!empty($server['suspension_cause'])) {
            $fields['Server status'] .= '<br>' . htmlspecialchars('Suspended by Proxmotion (' . $server['suspension_cause'] . ')' . (isset($server['suspension_reason']) && is_string($server['suspension_reason']) ? ': ' . $server['suspension_reason'] : ''), ENT_QUOTES, 'UTF-8');
        }

        $traffic = $this->presentTraffic($server, Lang::load('english'));

        if ($traffic !== null) {
            $fields['Traffic this period'] = htmlspecialchars($traffic['summary'] . ' — ' . $traffic['details'], ENT_QUOTES, 'UTF-8');
        }

        return $fields;
    }

    /**
     * A product addon of this service was activated: when module setting 6
     * maps it to a paid app, the server may install that app (docs/adr/0019).
     *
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
     * A product addon of this service was cancelled or terminated: the paid
     * app can no longer be installed (an installed copy stays).
     *
     * @return string|null the app, or null when the addon is not a paid app
     */
    public function revokeAddon(int $addonId): ?string
    {
        $addons = (new ServerOrder($this->params))->paidAppAddons();

        if (!isset($addons[$addonId])) {
            return null;
        }

        $server = $this->server();

        // Without a server (terminated) there is nothing left to revoke.
        if ($server !== null) {
            $this->client->revokeEntitlement((string) $server['id'], $addons[$addonId], $this->idempotencyKey('entitlement-revoke-' . $addonId));
        }

        return $addons[$addonId];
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

    /**
     * Keep a root password from Proxmotion on the WHMCS service (WHMCS stores it encrypted).
     */
    private function storePassword(?string $password): void
    {
        if ($password === null || !function_exists('localAPI')) {
            return;
        }

        localAPI('UpdateClientProduct', ['serviceid' => $this->params['serviceid'], 'servicepassword' => $password]);
    }

    /**
     * A unique key per operation: a retry after a lost connection is recognised by Proxmotion.
     */
    private function idempotencyKey(string $operation): string
    {
        return 'whmcs-' . $this->params['serviceid'] . '-' . $operation . '-' . bin2hex(random_bytes(8));
    }

    /**
     * The SSH keys for the template (docs/adr/0049), or null from a panel
     * that does not manage keys yet or could not be reached.
     *
     * @return array<string, mixed>|null
     */
    private function presentSshKeys(string $id): ?array
    {
        try {
            $data = $this->client->sshKeys($id);
        } catch (ApiException $e) {
            return null;
        }

        $keys = self::sshKeyList($data);
        // Proxmotion's limit; without one the form stays and Proxmotion refuses what is too many.
        $max = isset($data['max_keys']) && is_numeric($data['max_keys']) ? (int) $data['max_keys'] : null;

        return [
            'keys' => array_map(function (array $key) {
                return [
                    'fingerprint' => $key['fingerprint'],
                    'type' => $key['type'],
                    'comment' => $key['comment'],
                ];
            }, $keys),
            'hash' => self::sshKeysStateHash($keys),
            'full' => $max !== null && count($keys) >= $max,
        ];
    }

    /**
     * Stable digest of the current SSH keys so concurrent client area edits do not silently overwrite each other.
     *
     * @param list<array{type: string, fingerprint: string, comment: string, public_key: string}> $keys
     */
    private static function sshKeysStateHash(array $keys): string
    {
        return hash('sha256', (string) json_encode(array_column($keys, 'public_key')));
    }

    /**
     * The snapshots for the template (docs/adr/0051), or null when the
     * server may have none or Proxmotion cannot say (a panel before
     * snapshots, or an error): the rest of the page still shows.
     *
     * @return array<string, mixed>|null
     */
    private function presentSnapshots(string $id): ?array
    {
        try {
            $data = $this->client->snapshots($id);
        } catch (ApiException $e) {
            return null;
        }

        $slots = isset($data['slots']) ? (int) $data['slots'] : 0;

        if ($slots === 0) {
            return null;
        }

        $items = [];

        foreach (isset($data['snapshots']) && is_array($data['snapshots']) ? $data['snapshots'] : [] as $snapshot) {
            if (is_array($snapshot) && isset($snapshot['id'])) {
                $items[] = [
                    'id' => (string) $snapshot['id'],
                    'label' => isset($snapshot['label']) && is_string($snapshot['label']) && $snapshot['label'] !== '' ? $snapshot['label'] : $this->lang->get('snapshot_no_label'),
                    // Date and time as Proxmotion sent them (its own time zone).
                    'time' => isset($snapshot['created_at']) ? self::panelTime((string) $snapshot['created_at']) : '',
                ];
            }
        }

        $unavailable = isset($data['unavailable_reason']) && is_string($data['unavailable_reason']) ? $data['unavailable_reason'] : null;

        return [
            'items' => $items,
            'count' => $this->lang->get('snapshots_count', ['count' => count($items), 'slots' => $slots]),
            'canTake' => $unavailable === null && count($items) < $slots,
            'unavailable' => $unavailable,
        ];
    }

    /**
     * The backups for the template (docs/adr/0051 §4), or null when the
     * server may have none or Proxmotion cannot say (a panel before
     * backups, or an error): the rest of the page still shows.
     *
     * @return array<string, mixed>|null
     */
    private function presentBackups(string $id): ?array
    {
        try {
            $data = $this->client->backups($id);
        } catch (ApiException $e) {
            return null;
        }

        $slots = isset($data['slots']) ? (int) $data['slots'] : 0;

        if ($slots === 0) {
            return null;
        }

        $items = [];

        foreach (isset($data['backups']) && is_array($data['backups']) ? $data['backups'] : [] as $backup) {
            if (is_array($backup) && isset($backup['id'])) {
                $items[] = [
                    'id' => (string) $backup['id'],
                    'label' => isset($backup['label']) && is_string($backup['label']) && $backup['label'] !== ''
                        ? $backup['label']
                        : $this->lang->get(isset($backup['kind']) && $backup['kind'] === 'scheduled' ? 'backup_scheduled' : 'snapshot_no_label'),
                    // Date and time as Proxmotion sent them (its own time zone).
                    'time' => isset($backup['created_at']) ? self::panelTime((string) $backup['created_at']) : '',
                    'size' => isset($backup['size_bytes']) ? self::bytes((int) $backup['size_bytes']) : '',
                    'system' => isset($backup['os_template']) && is_string($backup['os_template']) ? $backup['os_template'] : '',
                    'restorable' => !isset($backup['restorable']) || $backup['restorable'] === true,
                    'reason' => isset($backup['unrestorable_reason']) && is_string($backup['unrestorable_reason']) ? $backup['unrestorable_reason'] : '',
                ];
            }
        }

        $unavailable = isset($data['unavailable_reason']) && is_string($data['unavailable_reason']) ? $data['unavailable_reason'] : null;
        // Scheduled backups (docs/adr/0051 §6); a panel before them sends no schedule.
        $schedule = isset($data['schedule']) && in_array($data['schedule'], ['daily', 'weekly'], true) ? $data['schedule'] : null;
        $next = isset($data['next_scheduled_at']) && is_string($data['next_scheduled_at']) ? self::panelTime($data['next_scheduled_at']) : '';

        return [
            'items' => $items,
            'count' => $this->lang->get('snapshots_count', ['count' => count($items), 'slots' => $slots]),
            'canTake' => $unavailable === null && count($items) < $slots,
            'unavailable' => $unavailable,
            'schedule' => $schedule === null ? '' : $this->lang->get('backups_schedule_' . $schedule),
            'next' => $schedule === null || $next === '' ? '' : $this->lang->get('backups_schedule_next', ['time' => $next]),
        ];
    }

    /**
     * Date and time as Proxmotion sent them (its own time zone), e.g. 2026-11-03 01:10.
     */
    private static function panelTime(string $iso): string
    {
        return substr(str_replace('T', ' ', $iso), 0, 16);
    }

    /**
     * The usage history for the template (docs/adr/0050): links to the
     * ranges and the charts as SVG. Null when Proxmotion cannot say (a panel
     * before usage history, or an error): the rest of the page still shows.
     *
     * @return array<string, mixed>|null
     */
    private function presentUsage(string $id, string $range): ?array
    {
        $ranges = ['day', 'week', 'month', 'year'];
        $range = in_array($range, $ranges, true) ? $range : 'day';

        try {
            $usage = $this->client->usage($id, $range);
        } catch (ApiException $e) {
            return null;
        }

        $points = isset($usage['points']) && is_array($usage['points']) ? array_values($usage['points']) : [];
        $buckets = isset($usage['traffic']['buckets']) && is_array($usage['traffic']['buckets']) ? array_values($usage['traffic']['buckets']) : [];
        $interval = isset($usage['traffic']['interval']) && in_array($usage['traffic']['interval'], ['hour', 'day', 'period'], true) ? (string) $usage['traffic']['interval'] : 'day';
        $from = isset($usage['from']) ? (string) $usage['from'] : '';
        $to = isset($usage['to']) ? (string) $usage['to'] : '';
        $seconds = isset($usage['interval_seconds']) ? max(1, (int) $usage['interval_seconds']) : 300;
        // Times as Proxmotion sent them (its own time zone), as precise as a point or bucket:
        // the time of day for 5-minute samples and hours of the last day, date and time for
        // the hours of a week or month, the date for days and the month for traffic periods.
        $time = function ($iso) use ($range) {
            if ($range === 'day') {
                return (string) substr($iso, 11, 5);
            }

            return $range === 'year' ? (string) substr($iso, 0, 10) : substr($iso, 0, 10) . ' ' . substr($iso, 11, 5);
        };
        $bucketTime = function ($iso) use ($interval) {
            if ($interval === 'hour') {
                return (string) substr($iso, 11, 5);
            }

            return $interval === 'period' ? (string) substr($iso, 0, 7) : (string) substr($iso, 0, 10);
        };
        $percent = function ($value) {
            return round($value, 1) . '%';
        };
        $traffic = function ($value) {
            return Module::bytes((int) $value);
        };
        $in = 0;
        $out = 0;

        foreach ($buckets as $bucket) {
            $in += isset($bucket['in_bytes']) ? (int) $bucket['in_bytes'] : 0;
            $out += isset($bucket['out_bytes']) ? (int) $bucket['out_bytes'] : 0;
        }

        return [
            'ranges' => array_map(function ($value) use ($range) {
                return ['value' => $value, 'label' => $this->lang->get('usage_range_' . $value), 'active' => $value === $range];
            }, $ranges),
            'empty' => $points === [],
            'cpu' => UsageChart::line($points, ['cpu_percent' => $this->lang->get('usage_cpu')], $from, $to, $seconds, 100.0, $percent, $time),
            'network' => UsageChart::line($points, ['net_in_rate' => $this->lang->get('usage_in'), 'net_out_rate' => $this->lang->get('usage_out')], $from, $to, $seconds, null, [self::class, 'bitRate'], $time),
            'trafficTitle' => $this->lang->get('usage_traffic_' . $interval),
            'traffic' => UsageChart::bars($buckets, ['in_bytes' => $this->lang->get('usage_in'), 'out_bytes' => $this->lang->get('usage_out')], $from, $to, $traffic, $bucketTime),
            'trafficTotal' => $this->lang->get('usage_traffic_total', ['in' => self::bytes($in), 'out' => self::bytes($out)]),
        ];
    }

    /**
     * Bytes per second in bits like port speeds: "820 Kbps", "12.4 Mbps".
     */
    public static function bitRate(float $bytesPerSecond): string
    {
        $value = max(0.0, $bytesPerSecond) * 8;
        $units = ['bps', 'Kbps', 'Mbps', 'Gbps', 'Tbps'];
        $unit = 0;

        while ($value >= 1000 && $unit < count($units) - 1) {
            $value /= 1000;
            $unit++;
        }

        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.') . ' ' . $units[$unit];
    }

    /**
     * The firewall for the template (docs/adr/0035).
     *
     * @param array<string, mixed> $firewall
     * @param list<array<string, mixed>> $rulesets
     * @return array<string, mixed>
     */
    private function presentFirewall(array $firewall, array $rulesets): array
    {
        $policy = self::policyOf($firewall);
        $rawRules = self::firewallRules($firewall);
        $rules = [];

        foreach ($rawRules as $index => $rule) {
            $rules[] = [
                'index' => $index,
                'action' => $this->lang->get($rule['action'] === 'drop' ? 'firewall_block' : 'firewall_allow'),
                'allows' => $rule['action'] !== 'drop',
                'protocol' => $rule['protocol'] === 'any' ? $this->lang->get('firewall_any') : strtoupper((string) $rule['protocol']),
                'port' => $rule['port'] !== null ? $rule['port'] : $this->lang->get('firewall_all_ports'),
                'source' => $rule['source'] !== null ? $rule['source'] : $this->lang->get('firewall_anywhere'),
                'comment' => $rule['comment'],
                'first' => $index === 0,
                'last' => false,
            ];
        }

        if ($rules !== []) {
            $rules[count($rules) - 1]['last'] = true;
        }

        $apps = [];

        foreach (isset($firewall['app_rules']) && is_array($firewall['app_rules']) ? $firewall['app_rules'] : [] as $rule) {
            if (is_array($rule) && isset($rule['app'], $rule['protocol'], $rule['port'])) {
                $apps[] = ['app' => (string) $rule['app'], 'port' => (int) $rule['port'], 'protocol' => strtoupper((string) $rule['protocol'])];
            }
        }

        return [
            'blocks' => $policy === 'drop',
            'hash' => self::firewallStateHash($policy, $rawRules),
            'rules' => $rules,
            'appRules' => $apps,
            'rulesets' => array_map(function (array $ruleset) {
                return [
                    'id' => isset($ruleset['id']) ? (string) $ruleset['id'] : '',
                    'name' => isset($ruleset['name']) ? (string) $ruleset['name'] : '',
                    'description' => isset($ruleset['description']) && is_string($ruleset['description']) ? $ruleset['description'] : '',
                ];
            }, $rulesets),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private static function firewallStateHash(string $policy, array $rules): string
    {
        return hash('sha256', (string) json_encode(['policy' => $policy, 'rules' => $rules]));
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    private function present(array $server): array
    {
        $resources = isset($server['resources']) && is_array($server['resources']) ? $server['resources'] : [];
        $status = (string) $server['status'];
        $power = isset($server['power_state']) && is_string($server['power_state']) ? $server['power_state'] : null;

        return [
            'id' => $server['id'],
            'hostname' => $server['hostname'],
            'status' => $status,
            'statusLabel' => $this->lang->get('status_' . $status),
            'active' => $status === 'active',
            'busy' => in_array($status, ['pending', 'provisioning', 'reinstalling', 'terminating'], true),
            'rebootRequired' => !empty($server['reboot_required']),
            'power' => $power,
            'powerLabel' => $this->lang->get($power === 'running' || $power === 'stopped' ? 'power_' . $power : 'power_unknown'),
            'os' => isset($server['os_template']['name']) ? $server['os_template']['name'] : null,
            'location' => isset($server['location']['name']) ? $server['location']['name'] : null,
            'cpu' => $this->lang->get('cpu_cores', ['count' => isset($resources['cpu_cores']) ? (int) $resources['cpu_cores'] : 0]),
            'memory' => $this->lang->get('memory', ['size' => self::size(isset($resources['memory_mib']) ? (int) $resources['memory_mib'] : 0)]),
            'disk' => $this->lang->get('disk', ['size' => self::size(isset($resources['disk_mib']) ? (int) $resources['disk_mib'] : 0)]),
            'addresses' => $this->addressesOf($server),
            'traffic' => $this->presentTraffic($server, $this->lang),
            'suspension' => $status === 'suspended' ? $this->presentSuspension($server) : null,
            'reinstalls' => $this->presentReinstalls($server),
        ];
    }

    /**
     * How many reinstalls are left (docs/adr/0045); allowed is false when
     * none are, so the form is not shown. Null when unlimited or Proxmotion
     * does not say (a panel before reinstall limits).
     *
     * @param array<string, mixed> $server
     * @return array{allowed: bool, message: string}|null
     */
    private function presentReinstalls(array $server): ?array
    {
        if (!isset($server['reinstalls']) || !is_array($server['reinstalls']) || !isset($server['reinstalls']['limit'])) {
            return null;
        }

        $reinstalls = $server['reinstalls'];
        $replace = [
            'limit' => (string) (int) $reinstalls['limit'],
            'days' => (string) (isset($reinstalls['period_days']) ? (int) $reinstalls['period_days'] : 0),
            'remaining' => (string) (isset($reinstalls['remaining']) ? (int) $reinstalls['remaining'] : 0),
        ];

        if ((int) $reinstalls['limit'] === 0) {
            return ['allowed' => false, 'message' => $this->lang->get('reinstalls_not_allowed')];
        }

        if ($replace['remaining'] === '0') {
            $time = isset($reinstalls['available_at']) ? (string) $reinstalls['available_at'] : '';

            return ['allowed' => false, 'message' => $this->lang->get('reinstalls_none_left', $replace + [
                // Proxmotion's time zone, as it sent the time.
                'time' => preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/', $time, $match) === 1 ? $match[1] . ' ' . $match[2] : $time,
            ])];
        }

        return ['allowed' => true, 'message' => $this->lang->get('reinstalls_left', $replace)];
    }

    /**
     * The traffic of the current period against the quota (docs/adr/0039), or
     * null when Proxmotion does not say (a panel before traffic accounting).
     *
     * @param array<string, mixed> $server
     * @return array{used: string, quota: string|null, percent: int|null, over: bool, summary: string, details: string, resets: string}|null
     */
    private function presentTraffic(array $server, Lang $lang): ?array
    {
        if (!isset($server['traffic']) || !is_array($server['traffic'])) {
            return null;
        }

        $traffic = $server['traffic'];
        $used = isset($traffic['counted_bytes']) ? max(0, (int) $traffic['counted_bytes']) : 0;
        $quota = isset($server['resources']['traffic_bytes']) ? (int) $server['resources']['traffic_bytes'] : 0;
        $percent = $quota > 0 ? (int) min(100, floor($used * 100.0 / $quota)) : null;
        $resets = self::dateOf(isset($traffic['period_end']) ? (string) $traffic['period_end'] : '');
        $replace = [
            'used' => self::bytes($used),
            'quota' => $quota > 0 ? self::bytes($quota) : '',
            'percent' => $percent !== null ? $percent : 0,
            'received' => self::bytes(isset($traffic['in_bytes']) ? (int) $traffic['in_bytes'] : 0),
            'sent' => self::bytes(isset($traffic['out_bytes']) ? (int) $traffic['out_bytes'] : 0),
            'date' => $resets,
        ];

        return [
            'used' => $replace['used'],
            'quota' => $quota > 0 ? $replace['quota'] : null,
            'percent' => $percent,
            'over' => $quota > 0 && $used >= $quota,
            'summary' => $lang->get($quota > 0 ? 'traffic_of_quota' : 'traffic_no_limit', $replace),
            'details' => $lang->get('traffic_details', $replace),
            'resets' => $resets,
        ];
    }

    /**
     * Why Proxmotion suspended the server itself (docs/adr/0039), or null
     * when the suspension is WHMCS's or an administrator's.
     *
     * @param array<string, mixed> $server
     * @return array{cause: string, message: string, reason: string|null}|null
     */
    private function presentSuspension(array $server): ?array
    {
        $cause = isset($server['suspension_cause']) && is_string($server['suspension_cause']) ? $server['suspension_cause'] : '';

        if ($cause !== 'traffic' && $cause !== 'usage') {
            return null;
        }

        return [
            'cause' => $cause,
            'message' => $this->lang->get('suspended_' . $cause, [
                'date' => self::dateOf(isset($server['traffic']['period_end']) ? (string) $server['traffic']['period_end'] : ''),
            ]),
            // Proxmotion's English explanation, e.g. "Traffic quota exceeded: 101 GB of 100 GB."
            'reason' => isset($server['suspension_reason']) && is_string($server['suspension_reason']) ? $server['suspension_reason'] : null,
        ];
    }

    /**
     * The date of an ISO 8601 time as Proxmotion sent it (its own time zone).
     */
    private static function dateOf(string $time): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $time, $match) === 1 ? $match[0] : '';
    }

    /**
     * Traffic in bytes as "512 MB", "4.2 GB" or "1.5 TB", in decimal units
     * like Proxmotion shows traffic (1 GB = 10⁹ bytes, as the traffic_gb option).
     */
    public static function bytes(int $bytes): string
    {
        $bytes = max(0, $bytes);

        if ($bytes < 1000000000) {
            return (int) round($bytes / 1000000) . ' MB';
        }

        $value = $bytes >= 1000000000000 ? $bytes / 1000000000000 : $bytes / 1000000000;

        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.') . ($bytes >= 1000000000000 ? ' TB' : ' GB');
    }

    /**
     * An installable app with its form inputs, labels in the customer's language.
     *
     * @param array<string, mixed> $app
     * @return array<string, mixed>
     */
    private function presentApp(array $app): array
    {
        return [
            'id' => (string) $app['id'],
            'name' => (string) $app['name'],
            'description' => $this->text(isset($app['description']) ? $app['description'] : null, ''),
            'inputs' => $this->presentInputs(isset($app['inputs']) && is_array($app['inputs']) ? $app['inputs'] : []),
            // docs/adr/0019: a paid app the server has no right to yet is offered to buy instead.
            'paid' => isset($app['billing']) && $app['billing'] === 'paid',
            'buy' => isset($app['entitled']) && $app['entitled'] === false,
            'licence_required' => isset($app['license']) && $app['license'] === 'external',
        ];
    }

    /**
     * Apps the reinstall form offers (docs/adr/0016 §5): those that fit the
     * server, that it may install (paid ones need an entitlement) and that
     * need no input without a default, since the form only picks the app.
     *
     * @return list<array<string, mixed>>
     */
    private function reinstallApps(string $serverId): array
    {
        $apps = [];

        try {
            $listed = $this->client->orderApps(null, $serverId);
        } catch (ApiException $e) {
            // Reinstalling still works without an app (e.g. a panel before mode=order).
            return [];
        }

        foreach ($listed as $app) {
            if (isset($app['entitled']) && $app['entitled'] === false) {
                continue;
            }

            foreach (isset($app['inputs']) && is_array($app['inputs']) ? $app['inputs'] : [] as $input) {
                if (is_array($input) && !empty($input['required']) && (!isset($input['default']) || $input['default'] === '')) {
                    continue 2;
                }
            }

            $apps[] = ['id' => (string) $app['id'], 'name' => (string) $app['name']];
        }

        return $apps;
    }

    /**
     * Where the customer buys addons of this service (paid apps, docs/adr/0019).
     */
    private function addonsUrl(): string
    {
        return 'cart.php?gid=addons&pid=' . rawurlencode((string) $this->params['serviceid']);
    }

    /**
     * Form fields of declared inputs (an app's or an action's), labels in the customer's language.
     *
     * @param array<mixed> $declared
     * @return list<array<string, mixed>>
     */
    private function presentInputs(array $declared): array
    {
        $inputs = [];

        foreach ($declared as $input) {
            if (!is_array($input) || !isset($input['key'], $input['type'])) {
                continue;
            }

            $inputs[] = [
                'key' => (string) $input['key'],
                'type' => (string) $input['type'],
                'label' => $this->text(isset($input['label']) ? $input['label'] : null, (string) $input['key']),
                'required' => !empty($input['required']),
                'default' => isset($input['default']) && is_scalar($input['default']) ? (is_bool($input['default']) ? ($input['default'] ? '1' : '0') : (string) $input['default']) : '',
                'options' => isset($input['options']) && is_array($input['options']) ? array_values(array_map('strval', $input['options'])) : [],
                'min' => isset($input['min']) ? (int) $input['min'] : null,
                'max' => isset($input['max']) ? (int) $input['max'] : null,
            ];
        }

        return $inputs;
    }

    /**
     * An installation with its status, outputs (texts shown, files as download
     * links), what can be done with it and its latest runs (docs/adr/0016).
     *
     * @param array<string, mixed> $installation
     * @param list<array<string, mixed>> $runs
     * @return array<string, mixed>
     */
    private function presentInstallation(array $installation, array $runs = []): array
    {
        $status = (string) $installation['status'];
        $actions = [];

        foreach (isset($installation['actions']) && is_array($installation['actions']) ? $installation['actions'] : [] as $action) {
            if (is_array($action) && isset($action['key'])) {
                $actions[] = [
                    'key' => (string) $action['key'],
                    'label' => $this->text(isset($action['label']) ? $action['label'] : null, (string) $action['key']),
                    'inputs' => $this->presentInputs(isset($action['inputs']) && is_array($action['inputs']) ? $action['inputs'] : []),
                ];
            }
        }

        $presentedRuns = [];

        foreach ($runs as $run) {
            $presentedRuns[] = $this->presentRun($run, $actions);
        }

        return [
            'id' => (string) $installation['id'],
            'name' => isset($installation['app']['name']) ? (string) $installation['app']['name'] : '',
            'status' => $status,
            'statusLabel' => $this->lang->get('app_status_' . $status),
            'busy' => in_array($status, ['queued', 'installing', 'uninstalling', 'upgrading'], true),
            'failed' => $status === 'failed',
            'canCancel' => $status === 'installing',
            'danger' => in_array($status, ['failed', 'uninstall_failed', 'upgrade_failed'], true),
            'progress' => isset($installation['progress']) ? (int) $installation['progress'] : 0,
            'error' => isset($installation['error']) && is_string($installation['error']) ? $installation['error'] : null,
            'outputs' => $this->presentOutputs($installation),
            'canUninstall' => !empty($installation['can_uninstall']),
            'upgrade' => $this->presentUpgrade($installation),
            'actions' => $actions,
            'runs' => $presentedRuns,
            'runBusy' => count(array_filter($presentedRuns, function (array $run) {
                return $run['busy'];
            })) > 0,
        ];
    }

    /**
     * The newer version the installation can be upgraded to with the inputs it adds, or null.
     *
     * @param array<string, mixed> $installation
     * @return array{version: string, label: string, inputs: list<array<string, mixed>>}|null
     */
    private function presentUpgrade(array $installation): ?array
    {
        $upgrade = isset($installation['upgrade']) && is_array($installation['upgrade']) ? $installation['upgrade'] : null;

        if ($upgrade === null || !isset($upgrade['version'])) {
            return null;
        }

        return [
            'version' => (string) $upgrade['version'],
            'label' => $this->lang->get('app_upgrade_to', ['version' => (string) $upgrade['version']]),
            'inputs' => $this->presentInputs(isset($upgrade['inputs']) && is_array($upgrade['inputs']) ? $upgrade['inputs'] : []),
        ];
    }

    /**
     * An uninstall, upgrade or action run with its status and outputs.
     *
     * @param array<string, mixed> $run
     * @param list<array<string, mixed>> $actions the installation's actions (for their labels)
     * @return array<string, mixed>
     */
    private function presentRun(array $run, array $actions): array
    {
        $status = (string) $run['status'];
        $label = $this->lang->get('app_uninstall');

        if (($run['kind'] ?? null) === 'upgrade') {
            $label = $this->lang->get('app_upgrade_to', ['version' => isset($run['target_version']) ? (string) $run['target_version'] : '']);
        }

        if (($run['kind'] ?? null) === 'action') {
            $label = isset($run['action']) ? (string) $run['action'] : '';

            foreach ($actions as $action) {
                if ($action['key'] === $label) {
                    $label = $action['label'];
                }
            }
        }

        return [
            'id' => (string) $run['id'],
            'label' => $label,
            'status' => $status,
            'statusLabel' => $this->lang->get('app_run_status_' . $status),
            'busy' => in_array($status, ['queued', 'running'], true),
            'failed' => $status === 'failed',
            'canCancel' => $status === 'running',
            'error' => isset($run['error']) && is_string($run['error']) ? $run['error'] : null,
            'outputs' => $this->presentOutputs($run),
        ];
    }

    /**
     * @param array<string, mixed> $item an installation or a run
     * @return list<array<string, mixed>>
     */
    private function presentOutputs(array $item): array
    {
        $outputs = [];

        foreach (isset($item['outputs']) && is_array($item['outputs']) ? $item['outputs'] : [] as $output) {
            if (!is_array($output) || !isset($output['key'])) {
                continue;
            }

            $value = isset($output['value']) && is_string($output['value']) ? $output['value'] : null;

            $outputs[] = [
                'key' => (string) $output['key'],
                'label' => $this->text(isset($output['label']) ? $output['label'] : null, (string) $output['key']),
                'file' => ($output['type'] ?? null) === 'file',
                'url' => ($output['type'] ?? null) === 'url' && $value !== null && preg_match('/^https?:\/\//i', $value) === 1,
                'value' => $value,
                'filename' => isset($output['filename']) && is_string($output['filename']) ? $output['filename'] : null,
            ];
        }

        return $outputs;
    }

    /**
     * A recipe text ({en, tr}) in the customer's language.
     *
     * @param mixed $text
     */
    private function text($text, string $fallback): string
    {
        if (!is_array($text) || !isset($text['en'])) {
            return $fallback;
        }

        $locale = $this->lang->get('locale');

        return isset($text[$locale]) && is_string($text[$locale]) ? $text[$locale] : (string) $text['en'];
    }

    /**
     * @param array<string, mixed> $server
     * @return list<array{address: string, version: int, ptr: string|null}>
     */
    private function addressesOf(array $server): array
    {
        $addresses = [];

        foreach (isset($server['addresses']) && is_array($server['addresses']) ? $server['addresses'] : [] as $address) {
            if (is_array($address) && isset($address['address'])) {
                $addresses[] = [
                    'address' => (string) $address['address'],
                    'version' => isset($address['version']) ? (int) $address['version'] : 4,
                    'ptr' => isset($address['ptr']) && is_string($address['ptr']) ? $address['ptr'] : null,
                ];
            }
        }

        return $addresses;
    }

    /**
     * MiB as "512 MB", "4 GB" or "1.5 TB".
     */
    public static function size(int $mib): string
    {
        if ($mib >= 1024 * 1024) {
            return rtrim(rtrim(number_format($mib / 1024 / 1024, 1, '.', ''), '0'), '.') . ' TB';
        }

        if ($mib >= 1024) {
            return rtrim(rtrim(number_format($mib / 1024, 1, '.', ''), '0'), '.') . ' GB';
        }

        return $mib . ' MB';
    }
}
