<?php

/*
 * Proxmotion server module for WHMCS 8 and 9 (PHP 7.2+).
 *
 * A thin client of the Proxmotion billing API: Proxmotion does the work, this
 * module maps WHMCS services onto it. Setup: README.md next to this file.
 */

use Proxmotion\Whmcs\ApiException;
use Proxmotion\Whmcs\Lang;
use Proxmotion\Whmcs\Module;
use Proxmotion\Whmcs\ServerOrder;
use Proxmotion\Whmcs\StepUp;
use Proxmotion\Whmcs\StepUpStore;
use Proxmotion\Whmcs\VerificationRequired;
use Proxmotion\Whmcs\WhmcsStepUpStore;
use Proxmotion\Whmcs\WhmcsUsageStore;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/autoload.php';

/**
 * @return array<string, mixed>
 */
function proxmotion_MetaData()
{
    return [
        'DisplayName' => 'Proxmotion',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultSSLPort' => '443',
        'DefaultNonSSLPort' => '80',
        'ServiceSingleSignOnLabel' => false,
        'AdminSingleSignOnLabel' => false,
    ];
}

/**
 * Product module settings: configoption1 to configoption6. The lists are
 * loaded from Proxmotion with the product's server.
 *
 * @return array<string, array<string, mixed>>
 */
function proxmotion_ConfigOptions()
{
    return [
        'Package' => [
            'Type' => 'dropdown',
            'Loader' => 'proxmotion_LoaderPackages',
            'SimpleMode' => true,
            'Description' => 'Resources of the server (configurable options may override them). Without a package, cpu_cores, memory and disk options are required.',
        ],
        'Location' => [
            'Type' => 'dropdown',
            'Loader' => 'proxmotion_LoaderLocations',
            'SimpleMode' => true,
            'Description' => 'Unless the "location" configurable option is chosen',
        ],
        'OS template' => [
            'Type' => 'dropdown',
            'Loader' => 'proxmotion_LoaderOsTemplates',
            'SimpleMode' => true,
            'Description' => 'Unless the "os_template" configurable option is chosen',
        ],
        'Network model' => [
            'Type' => 'dropdown',
            'Options' => [
                'default' => 'First model of the package (bridged without a package)',
                'bridged' => 'Bridged',
                'routed' => 'Routed',
            ],
            'Default' => 'default',
            'SimpleMode' => true,
        ],
        'Restart after upgrades' => [
            'Type' => 'yesno',
            'Description' => 'Restart the server right away when an upgrade or downgrade changes CPU or memory; otherwise they take effect at its next restart',
            'SimpleMode' => true,
        ],
        'Paid app addons' => [
            'Type' => 'textarea',
            'Rows' => 3,
            'Description' => 'Product addons that sell a paid app: one "addon id=app id" per line, e.g. 12=cpanel. Activating the addon lets the server install the app; cancelling it stops new installs.',
            'SimpleMode' => true,
        ],
    ];
}

/**
 * @param array<string, mixed> $params
 * @return array<string, string>
 */
function proxmotion_LoaderPackages(array $params)
{
    // "none": the resources come from configurable options only (see README.md).
    return [ServerOrder::NO_PACKAGE => 'No package (resources from configurable options)']
        + proxmotion_options(Module::fromParams($params)->client()->packages());
}

/**
 * @param array<string, mixed> $params
 * @return array<string, string>
 */
function proxmotion_LoaderLocations(array $params)
{
    return proxmotion_options(Module::fromParams($params)->client()->locations());
}

/**
 * @param array<string, mixed> $params
 * @return array<string, string>
 */
function proxmotion_LoaderOsTemplates(array $params)
{
    return proxmotion_options(Module::fromParams($params)->client()->osTemplates());
}

/**
 * @param list<array<string, mixed>> $items
 * @return array<string, string> id => name
 */
function proxmotion_options(array $items)
{
    $options = [];

    foreach ($items as $item) {
        if (isset($item['id'], $item['name'])) {
            $options[(string) $item['id']] = (string) $item['name'];
        }
    }

    return $options;
}

/**
 * Runs a module command and turns failures into the message WHMCS shows.
 *
 * @param array<string, mixed> $params
 * @param callable(Module): string $command
 * @param bool $customer whether a customer reads the message
 * @param StepUp|null $stepUp the customer's verification; null when nobody could be verified
 * @param bool $verified whether sensitive actions need one
 * @throws VerificationRequired when a customer has to enter a code first
 */
function proxmotion_run(array $params, callable $command, bool $customer = false, ?StepUp $stepUp = null, bool $verified = false): string
{
    $module = null;

    try {
        $module = Module::fromParams($params);

        if ($verified) {
            $module->requireVerification($stepUp);
        }

        return $command($module);
    } catch (VerificationRequired $e) {
        throw $e;
    } catch (ApiException $e) {
        return $customer && $module !== null ? $module->customerMessage($e) : $e->describe();
    } catch (Exception $e) {
        logModuleCall('proxmotion', 'error', '', $e->getMessage(), '', []);

        return 'Proxmotion module error: ' . $e->getMessage();
    }
}

/**
 * Whether an administrator or WHMCS's API acts. An extension may use the API
 * within a customer's request: with a client signed in, it is the customer.
 */
function proxmotion_isStaff(bool $adminArea, bool $api): bool
{
    return $adminArea || ($api && proxmotion_signedInClient() === 0);
}

/**
 * Runs a state-changing client area action: outside the admin area and
 * WHMCS's API (ModuleCustom), only POST requests carrying a valid WHMCS CSRF
 * token are accepted. Sensitive ones also need an emailed code.
 *
 * @param array<string, mixed> $params
 * @param callable(Module): string $command
 * @param string $action the custom action the form with the code is sent to again
 */
function proxmotion_runClientPost(array $params, callable $command, string $action): string
{
    $staff = proxmotion_isStaff(defined('ADMINAREA'), defined('APICALL'));

    if (!$staff) {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';

        if ($method !== 'POST') {
            return Module::fromParams($params)->lang()->get('invalid_request');
        }

        if (function_exists('check_token')) {
            check_token('WHMCS.default');
        }
    }

    return $staff
        ? proxmotion_run($params, $command)
        : proxmotion_runVerified($params, $command, $action, proxmotion_postedFields($_POST));
}

/**
 * Runs a customer's action. When it needs a code, the overview WHMCS shows
 * next asks for it and sends the same fields again (docs/adr/0075).
 *
 * @param array<string, mixed> $params
 * @param callable(Module): string $command
 * @param array<string, string> $fields
 */
function proxmotion_runVerified(array $params, callable $command, string $action, array $fields): string
{
    $lang = Module::fromParams($params)->lang();

    try {
        $stepUp = proxmotion_stepUp($params, $lang);
        $result = proxmotion_run($params, $command, true, $stepUp, true);

        if ($stepUp !== null) {
            $stepUp->finished($result === 'success');
        }

        return $result;
    } catch (VerificationRequired $e) {
        if (!headers_sent()) {
            header('Cache-Control: no-store');
        }

        proxmotion_pendingVerification([
            'action' => $action,
            'challenge' => $e->challenge(),
            'message' => $e->getMessage(),
            'fields' => $fields,
            'password' => $action === 'SetPassword',
        ]);

        return $e->getMessage();
    } catch (Exception $e) {
        logModuleCall('proxmotion', 'verification', '', $e->getMessage(), '', []);

        return $lang->get('verify_unavailable');
    }
}

/**
 * The verification of the signed-in customer, or null when WHMCS's session
 * does not belong to the owner of the service (then no sensitive action runs).
 *
 * @param array<string, mixed> $params
 */
function proxmotion_stepUp(array $params, Lang $lang): ?StepUp
{
    $secret = Module::verificationSecret($params);
    $client = proxmotion_signedInClient();

    if ($secret === '' || $client <= 0 || !isset($params['userid']) || $client !== (int) $params['userid'] || !isset($_SESSION)) {
        return null;
    }

    if (!isset($_SESSION['proxmotion_verification']) || !is_string($_SESSION['proxmotion_verification'])) {
        $_SESSION['proxmotion_verification'] = bin2hex(random_bytes(16));
    }

    return new StepUp(proxmotion_stepUpStore(), $lang, $secret, [
        'client' => $client,
        'service' => (int) $params['serviceid'],
        'session' => $_SESSION['proxmotion_verification'],
        'address' => proxmotion_remoteAddress(),
    ], $_POST);
}

/**
 * The store of the verification; the tests pass their own.
 */
function proxmotion_stepUpStore(?StepUpStore $replace = null): StepUpStore
{
    static $store = null;

    if ($replace !== null) {
        $store = $replace;
    }

    return $store !== null ? $store : new WhmcsStepUpStore();
}

/**
 * The client whose account is signed in: WHMCS 8's CurrentUser, else the session.
 */
function proxmotion_signedInClient(): int
{
    $class = '\\WHMCS\\Authentication\\CurrentUser';

    if (class_exists($class)) {
        $client = (new $class())->client();

        return is_object($client) && isset($client->id) ? (int) $client->id : 0;
    }

    return isset($_SESSION['uid']) && is_scalar($_SESSION['uid']) ? (int) $_SESSION['uid'] : 0;
}

/**
 * The customer's address, behind the proxies WHMCS trusts.
 */
function proxmotion_remoteAddress(): string
{
    $current = ['\\WHMCS\\Utility\\Environment\\CurrentRequest', 'getIP'];
    $address = is_callable($current) ? call_user_func($current) : null;

    if (is_string($address) && $address !== '') {
        return $address;
    }

    return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
}

/**
 * The code form the overview shows in this request; null without one.
 *
 * @param array{action: string, challenge: string, message: string, fields: array<string, string>, password: bool}|null $set
 * @return array{action: string, challenge: string, message: string, fields: array<string, string>, password: bool}|null
 */
function proxmotion_pendingVerification(?array $set = null): ?array
{
    static $pending = null;

    if ($set !== null) {
        $pending = $set;
    }

    return $pending;
}

/**
 * The fields of a form to send again, by input name; not the CSRF token, the
 * code or a password.
 *
 * @param array<int|string, mixed> $post
 * @return array<string, string>
 */
function proxmotion_postedFields(array $post): array
{
    $fields = [];

    foreach ($post as $name => $value) {
        if (in_array($name, ['token', 'pmx_challenge', 'pmx_code', 'pmx_resend', 'new_password'], true)) {
            continue;
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_scalar($item)) {
                    $fields[$name . '[' . $key . ']'] = proxmotion_decoded((string) $item);
                }
            }
        } elseif (is_scalar($value)) {
            $fields[(string) $name] = proxmotion_decoded((string) $value);
        }
    }

    return $fields;
}

/**
 * A posted value as the customer typed it: WHMCS encodes HTML characters in
 * $_POST, and a value sent again would be encoded twice.
 */
function proxmotion_decoded(string $value): string
{
    $decode = ['\\WHMCS\\Input\\Sanitize', 'decode'];
    $decoded = is_callable($decode) ? call_user_func($decode, $value) : $value;

    return is_string($decoded) ? $decoded : $value;
}

/**
 * @param array<string, mixed> $params
 * @return array{success: bool, error: string}
 */
function proxmotion_TestConnection(array $params)
{
    try {
        return Module::fromParams($params)->testConnection();
    } catch (ApiException $e) {
        return ['success' => false, 'error' => $e->describe()];
    } catch (Exception $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_CreateAccount(array $params): string
{
    return proxmotion_run($params, function (Module $module) {
        return $module->create();
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_SuspendAccount(array $params): string
{
    return proxmotion_run($params, function (Module $module) {
        return $module->suspend();
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_UnsuspendAccount(array $params): string
{
    return proxmotion_run($params, function (Module $module) {
        return $module->unsuspend();
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_TerminateAccount(array $params): string
{
    return proxmotion_run($params, function (Module $module) {
        return $module->terminate();
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_ChangePassword(array $params): string
{
    $command = function (Module $module) {
        return $module->changePassword();
    };

    // Administrators, WHMCS's API and its cron; WHMCS checked the CSRF token of the customer's form.
    if (proxmotion_isStaff(defined('ADMINAREA'), defined('APICALL') || (PHP_SAPI === 'cli' && !defined('CLIENTAREA')))) {
        return proxmotion_run($params, $command);
    }

    return proxmotion_runVerified($params, $command, 'SetPassword', []);
}

/**
 * The customer's password change again, with the code WHMCS's own form cannot carry.
 *
 * @param array<string, mixed> $params
 */
function proxmotion_SetPassword(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->setPassword(isset($_POST['new_password']) && is_scalar($_POST['new_password']) ? proxmotion_decoded((string) $_POST['new_password']) : '');
    }, 'SetPassword');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_ChangePackage(array $params): string
{
    return proxmotion_run($params, function (Module $module) {
        return $module->changePackage();
    });
}

/**
 * Buttons on the service page of the WHMCS admin area.
 *
 * @return array<string, string>
 */
function proxmotion_AdminCustomButtonArray()
{
    return [
        'Start' => 'Start',
        'Shut down' => 'Shutdown',
        'Reboot' => 'Reboot',
        'Force stop' => 'Stop',
        'Reset root password' => 'ResetPassword',
    ];
}

/**
 * Functions the client area template may call (modop=custom&a=…).
 *
 * @return list<string>
 */
function proxmotion_ClientAreaAllowedFunctions()
{
    return ['Start', 'Shutdown', 'Reboot', 'Stop', 'Console', 'ResetPassword', 'Reinstall', 'SetRdns', 'ChangeHostname', 'InstallApp', 'RetryApp', 'CancelApp', 'UninstallApp', 'UpgradeApp', 'RunAppAction', 'DownloadAppFile', 'Firewall', 'SshKeys', 'Snapshots', 'Backups', 'DownloadBackup', 'SetPassword'];
}

/**
 * Change the server's firewall (docs/adr/0035); the form's "op" says how.
 *
 * @param array<string, mixed> $params
 */
function proxmotion_Firewall(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->firewall($_POST);
    }, 'Firewall');
}

/**
 * Add or delete an SSH key of the server (docs/adr/0049); the form's "op" says which.
 *
 * @param array<string, mixed> $params
 */
function proxmotion_SshKeys(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->sshKeys($_POST);
    }, 'SshKeys');
}

/**
 * Take, roll back to or delete a snapshot (docs/adr/0051); the form's "op" says which.
 *
 * @param array<string, mixed> $params
 */
function proxmotion_Snapshots(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->snapshots($_POST);
    }, 'Snapshots');
}

/**
 * Take, restore or delete a backup (docs/adr/0051 §4); the form's "op" says which.
 *
 * @param array<string, mixed> $params
 */
function proxmotion_Backups(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->backups($_POST);
    }, 'Backups');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_UninstallApp(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->uninstallApp($_POST);
    }, 'UninstallApp');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_UpgradeApp(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->upgradeApp($_POST);
    }, 'UpgradeApp');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_RunAppAction(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->runAppAction($_POST);
    }, 'RunAppAction');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_InstallApp(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->installApp($_POST);
    }, 'InstallApp');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_RetryApp(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->retryApp($_POST);
    }, 'RetryApp');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_CancelApp(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->cancelApp($_POST);
    }, 'CancelApp');
}

/**
 * Sends a file output of an installed app (e.g. a VPN profile), fetched from
 * Proxmotion now; WHMCS never stores it.
 *
 * @param array<string, mixed> $params
 */
function proxmotion_DownloadAppFile(array $params): string
{
    $file = null;
    $error = proxmotion_run($params, function (Module $module) use (&$file) {
        $file = $module->appFile(
            isset($_GET['installation']) && is_scalar($_GET['installation']) ? (string) $_GET['installation'] : '',
            isset($_GET['output']) && is_scalar($_GET['output']) ? (string) $_GET['output'] : '',
            isset($_GET['run']) && is_scalar($_GET['run']) ? (string) $_GET['run'] : ''
        );

        return 'success';
    }, true);

    if ($error !== 'success' || $file === null) {
        return $error !== 'success' ? $error : Module::fromParams($params)->lang()->get('file_unavailable');
    }

    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="' . $file['filename'] . '"');
    header('Content-Length: ' . strlen($file['content']));
    header('Cache-Control: no-store');
    echo $file['content'];
    exit;
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_Start(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->power('start');
    }, 'Start');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_Shutdown(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->power('shutdown');
    }, 'Shutdown');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_Reboot(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->power('reboot');
    }, 'Reboot');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_Stop(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->power('stop');
    }, 'Stop');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_ResetPassword(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->resetPassword();
    }, 'ResetPassword');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_Reinstall(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->reinstall($_POST);
    }, 'Reinstall');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_SetRdns(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->setRdns($_POST);
    }, 'SetRdns');
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_ChangeHostname(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->changeHostname($_POST);
    }, 'ChangeHostname');
}

/**
 * Opens the console: a one-time link from Proxmotion, valid for 60 seconds.
 *
 * @param array<string, mixed> $params
 */
function proxmotion_Console(array $params): string
{
    return proxmotion_openPanelLink($params, 'Console', 'console_unavailable', function (Module $module) {
        return $module->consoleUrl();
    }, 'proxmotion_isPanelUrl');
}

/**
 * Downloads a backup or its export: a one-time link from Proxmotion, valid for 60 seconds.
 *
 * @param array<string, mixed> $params
 */
function proxmotion_DownloadBackup(array $params): string
{
    return proxmotion_openPanelLink($params, 'DownloadBackup', 'backup_export_unavailable', function (Module $module) {
        return $module->backupDownloadUrl($_POST);
    }, 'proxmotion_isDownloadUrl');
}

/**
 * Sends the customer's browser to a one-time link of the panel, or returns why not.
 *
 * @param array<string, mixed> $params
 * @param string $action the custom action, as for proxmotion_runClientPost()
 * @param string $unavailable the text without a usable link
 * @param callable(Module): string $link
 * @param callable(string, string): bool $allowed whether the link may be opened, given the panel's address
 */
function proxmotion_openPanelLink(array $params, string $action, string $unavailable, callable $link, callable $allowed): string
{
    $url = '';
    $error = proxmotion_runClientPost($params, function (Module $module) use (&$url, $link) {
        $url = $link($module);

        return 'success';
    }, $action);

    if ($error !== 'success') {
        return $error;
    }

    if ($url === '' || !$allowed($url, Module::baseUrl($params))) {
        if ($url !== '') {
            proxmotion_logRefusedUrl('panel link', $url, Module::baseUrl($params));
        }

        return Module::fromParams($params)->lang()->get($unavailable);
    }

    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: ' . $url, true, 302);
    exit;
}

/**
 * Whether $url points to the panel of $baseUrl: the same host and port, no
 * user part, no characters browsers read differently from PHP's parse_url()
 * (a backslash, spaces, control characters), and never from HTTPS to HTTP.
 */
function proxmotion_isPanelUrl(string $url, string $baseUrl): bool
{
    if (preg_match('#^https?://[^\\\\\s\x00-\x1f\x7f]+$#i', $url) !== 1) {
        return false;
    }

    $target = parse_url($url);
    $panel = parse_url($baseUrl);

    if (!is_array($target) || !is_array($panel) || !isset($target['host'], $target['scheme'], $panel['host'], $panel['scheme'])) {
        return false;
    }

    if (isset($target['user']) || isset($target['pass']) || strcasecmp($panel['host'], $target['host']) !== 0) {
        return false;
    }

    $targetScheme = strtolower($target['scheme']);
    $panelScheme = strtolower($panel['scheme']);

    if ($panelScheme === 'https' && $targetScheme !== 'https') {
        return false;
    }

    $targetPort = isset($target['port']) ? (int) $target['port'] : ($targetScheme === 'https' ? 443 : 80);
    $panelPort = isset($panel['port']) ? (int) $panel['port'] : ($panelScheme === 'https' ? 443 : 80);

    // http → https on the default ports is the same panel.
    return $targetPort === $panelPort || ($panelScheme !== $targetScheme && !isset($target['port']) && !isset($panel['port']));
}

/**
 * Whether $url downloads a backup: on the panel, or on the address of its own
 * that administrators may give downloads (Proxmotion docs/adr/0086). The other
 * host is taken from the panel's answer, so only a download's signed path counts
 * there, and an HTTPS panel never leads to HTTP.
 */
function proxmotion_isDownloadUrl(string $url, string $baseUrl): bool
{
    $target = parse_url($url);

    // The address's own host and port in place of the panel's: every other rule stays.
    if (is_array($target) && isset($target['host'], $target['path'], $target['query']) && strpos($target['query'], 'signature=') !== false
        && preg_match('#\A/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z#', $target['path']) === 1) {
        $scheme = stripos($baseUrl, 'https://') === 0 ? 'https' : 'http';
        $port = isset($target['port']) ? ':' . $target['port'] : '';

        return proxmotion_isPanelUrl($url, $scheme . '://' . $target['host'] . $port);
    }

    return proxmotion_isPanelUrl($url, $baseUrl);
}

/**
 * Says in the module log why a link of the panel was not opened: the usual
 * cause is a WHMCS server whose hostname is not the panel's APP_URL. Only the
 * addresses are logged, never the signed link.
 */
function proxmotion_logRefusedUrl(string $action, string $url, string $baseUrl): void
{
    $parts = parse_url($url);
    $address = is_array($parts) && isset($parts['scheme'], $parts['host'])
        ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
        : 'an unreadable address';

    logModuleCall('proxmotion', $action, '', 'The link was not opened: it points to ' . $address . ', but this WHMCS server is set to ' . $baseUrl
        . '. Hostname, port and Secure of the WHMCS server must match the address in Proxmotion\'s APP_URL.', '', []);
}

/**
 * WHMCS's daily usage update, once per WHMCS server of this module: the
 * month's traffic and quota of each service (bwusage/bwlimit in MB, docs/adr/0039).
 *
 * @param array<string, mixed> $params
 */
function proxmotion_UsageUpdate(array $params): string
{
    return proxmotion_run($params, function (Module $module) {
        return $module->usageUpdate(new WhmcsUsageStore());
    });
}

/**
 * The service overview in the client area.
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function proxmotion_ClientArea(array $params)
{
    // The usage range is a link of the overview (docs/adr/0050).
    $area = Module::fromParams($params)->clientArea(isset($_GET['pmxrange']) && is_string($_GET['pmxrange']) ? $_GET['pmxrange'] : 'day');
    $area['templateVariables']['pmx']['verification'] = proxmotion_pendingVerification();

    return $area;
}

/**
 * Server details on the service page of the WHMCS admin area.
 *
 * @param array<string, mixed> $params
 * @return array<string, string>
 */
function proxmotion_AdminServicesTabFields(array $params)
{
    try {
        return Module::fromParams($params)->adminServiceFields();
    } catch (ApiException $e) {
        return ['Proxmotion' => htmlspecialchars($e->describe(), ENT_QUOTES, 'UTF-8')];
    } catch (Exception $e) {
        return ['Proxmotion' => htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')];
    }
}
