<?php

/*
 * Proxmotion server module for WHMCS 8 and 9 (PHP 7.2+).
 *
 * A thin client of the Proxmotion billing API: Proxmotion does the work, this
 * module maps WHMCS services onto it. Setup: README.md next to this file.
 */

use Proxmotion\Whmcs\ApiException;
use Proxmotion\Whmcs\Module;
use Proxmotion\Whmcs\ServerOrder;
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
 */
function proxmotion_run(array $params, callable $command, bool $customer = false): string
{
    $module = null;

    try {
        $module = Module::fromParams($params);

        return $command($module);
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
 * The id of the client signed in to the client area, 0 without one.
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
 * Runs a state-changing client area action: outside the admin area and
 * WHMCS's API (ModuleCustom), only POST requests carrying a valid WHMCS CSRF
 * token are accepted.
 *
 * @param array<string, mixed> $params
 * @param callable(Module): string $command
 */
function proxmotion_runClientPost(array $params, callable $command): string
{
    $customer = !proxmotion_isStaff(defined('ADMINAREA'), defined('APICALL'));

    if ($customer) {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';

        if ($method !== 'POST') {
            return Module::fromParams($params)->lang()->get('invalid_request');
        }

        if (function_exists('check_token')) {
            check_token('WHMCS.default');
        }
    }

    return proxmotion_run($params, $command, $customer);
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
    return proxmotion_run($params, function (Module $module) {
        return $module->changePassword();
    });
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
    return ['Start', 'Shutdown', 'Reboot', 'Stop', 'Console', 'ResetPassword', 'Reinstall', 'SetRdns', 'ChangeHostname', 'InstallApp', 'RetryApp', 'CancelApp', 'UninstallApp', 'UpgradeApp', 'RunAppAction', 'DownloadAppFile', 'Firewall', 'SshKeys', 'Snapshots', 'Backups', 'DownloadBackup'];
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
    });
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
    });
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
    });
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
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_UninstallApp(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->uninstallApp($_POST);
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_UpgradeApp(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->upgradeApp($_POST);
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_RunAppAction(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->runAppAction($_POST);
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_InstallApp(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->installApp($_POST);
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_RetryApp(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->retryApp($_POST);
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_CancelApp(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->cancelApp($_POST);
    });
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
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_Shutdown(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->power('shutdown');
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_Reboot(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->power('reboot');
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_Stop(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->power('stop');
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_ResetPassword(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->resetPassword();
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_Reinstall(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->reinstall($_POST);
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_SetRdns(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->setRdns($_POST);
    });
}

/**
 * @param array<string, mixed> $params
 */
function proxmotion_ChangeHostname(array $params): string
{
    return proxmotion_runClientPost($params, function (Module $module) {
        return $module->changeHostname($_POST);
    });
}

/**
 * Opens the console: a one-time link from Proxmotion, valid for 60 seconds.
 *
 * @param array<string, mixed> $params
 */
function proxmotion_Console(array $params): string
{
    return proxmotion_openPanelLink($params, 'console_unavailable', function (Module $module) {
        return $module->consoleUrl();
    });
}

/**
 * Downloads a backup or its export: a one-time link from Proxmotion, valid for 60 seconds.
 *
 * @param array<string, mixed> $params
 */
function proxmotion_DownloadBackup(array $params): string
{
    return proxmotion_openPanelLink($params, 'backup_export_unavailable', function (Module $module) {
        return $module->backupDownloadUrl($_POST);
    });
}

/**
 * Sends the customer's browser to a one-time link of the panel, or returns why not.
 *
 * @param array<string, mixed> $params
 * @param string $unavailable the text without a usable link
 * @param callable(Module): string $link
 */
function proxmotion_openPanelLink(array $params, string $unavailable, callable $link): string
{
    $url = '';
    $error = proxmotion_runClientPost($params, function (Module $module) use (&$url, $link) {
        $url = $link($module);

        return 'success';
    });

    if ($error !== 'success') {
        return $error;
    }

    if ($url === '' || !proxmotion_isPanelUrl($url, Module::baseUrl($params))) {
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
    return Module::fromParams($params)->clientArea(isset($_GET['pmxrange']) && is_string($_GET['pmxrange']) ? $_GET['pmxrange'] : 'day');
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
