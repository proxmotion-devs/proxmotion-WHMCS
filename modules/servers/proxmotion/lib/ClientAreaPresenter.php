<?php

namespace Proxmotion\Whmcs;

/**
 * Formats API data into the view-models expected by templates/overview.tpl.
 */
class ClientAreaPresenter
{
    /** @var Lang */
    private $lang;

    /** @var int */
    private $serviceId;

    public function __construct(Lang $lang, int $serviceId)
    {
        $this->lang = $lang;
        $this->serviceId = $serviceId;
    }

    /**
     * @param array<string, mixed> $server
     * @return array<string, mixed>
     */
    public function present(array $server): array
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
            'addresses' => self::addressesOf($server),
            'traffic' => $this->presentTraffic($server, $this->lang),
            'suspension' => $status === 'suspended' ? $this->presentSuspension($server) : null,
            'reinstalls' => $this->presentReinstalls($server),
        ];
    }

    /**
     * The maintenance notice (docs/adr/0078): our text with the end, if known, and
     * the administrators' own message, which is plain text.
     *
     * @param array<string, mixed> $maintenance message, until
     * @return array{notice: string, message: string|null}
     */
    public function presentMaintenance(array $maintenance): array
    {
        $until = isset($maintenance['until']) && is_string($maintenance['until']) ? self::localTime($maintenance['until']) : '';
        $message = isset($maintenance['message']) && is_string($maintenance['message']) ? trim($maintenance['message']) : '';

        return [
            'notice' => $until === '' ? $this->lang->get('maintenance') : $this->lang->get('maintenance_until', ['time' => $until]),
            'message' => $message === '' ? null : $message,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function presentSshKeysData(array $data): array
    {
        $keys = self::sshKeyList($data);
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
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function presentSnapshotsData(array $data): ?array
    {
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
     * @param array<string, mixed> $data
     * @param array<string, list<array<string, mixed>>> $exports the exports of each backup, latest first
     * @return array<string, mixed>|null
     */
    public function presentBackupsData(array $data, array $exports = []): ?array
    {
        $slots = isset($data['slots']) ? (int) $data['slots'] : 0;

        if ($slots === 0) {
            return null;
        }

        $items = [];
        $targets = [];

        foreach (isset($data['export_targets']) && is_array($data['export_targets']) ? $data['export_targets'] : [] as $target) {
            if (is_array($target) && isset($target['id'], $target['name'])) {
                $targets[(string) $target['id']] = (string) $target['name'];
            }
        }

        foreach (isset($data['backups']) && is_array($data['backups']) ? $data['backups'] : [] as $backup) {
            if (is_array($backup) && isset($backup['id'])) {
                $downloadable = isset($backup['downloadable']) && $backup['downloadable'] === true;
                // Backups on a Proxmox Backup Server are only downloaded. Panels before 1.0.9 do not say.
                $exportable = isset($backup['exportable']) ? $backup['exportable'] === true : $downloadable;
                $ofBackup = isset($exports[(string) $backup['id']]) ? $exports[(string) $backup['id']] : [];
                $items[] = [
                    'id' => (string) $backup['id'],
                    'label' => isset($backup['label']) && is_string($backup['label']) && $backup['label'] !== ''
                        ? $backup['label']
                        : $this->lang->get(isset($backup['kind']) && $backup['kind'] === 'scheduled' ? 'backup_scheduled' : 'snapshot_no_label'),
                    'time' => isset($backup['created_at']) ? self::panelTime((string) $backup['created_at']) : '',
                    'size' => isset($backup['size_bytes']) ? self::bytes((int) $backup['size_bytes']) : '',
                    'system' => isset($backup['os_template']) && is_string($backup['os_template']) ? $backup['os_template'] : '',
                    'restorable' => !isset($backup['restorable']) || $backup['restorable'] === true,
                    'reason' => isset($backup['unrestorable_reason']) && is_string($backup['unrestorable_reason']) ? $backup['unrestorable_reason'] : '',
                    'downloadable' => $downloadable,
                    'exports' => $this->presentExports($ofBackup),
                    'exportTargets' => $exportable ? self::freeTargets($targets, $ofBackup) : [],
                ];
            }
        }

        $unavailable = isset($data['unavailable_reason']) && is_string($data['unavailable_reason']) ? $data['unavailable_reason'] : null;
        $schedule = isset($data['schedule']) && in_array($data['schedule'], ['daily', 'weekly', 'monthly'], true) ? $data['schedule'] : null;
        $next = isset($data['next_scheduled_at']) && is_string($data['next_scheduled_at']) ? self::panelTime($data['next_scheduled_at']) : '';
        $replaces = isset($data['replaces']) && is_array($data['replaces']) && isset($data['replaces']['id']) ? $this->presentReplaced($data['replaces']) : null;

        return [
            'items' => $items,
            'count' => $this->lang->get('snapshots_count', ['count' => count($items), 'slots' => $slots]),
            'canTake' => $unavailable === null && (count($items) < $slots || $replaces !== null),
            'replaces' => $replaces,
            'unavailable' => $unavailable,
            'schedule' => $schedule === null ? '' : $this->lang->get('backups_schedule_' . $schedule),
            'next' => $schedule === null || $next === '' ? '' : $this->lang->get('backups_schedule_next', ['time' => $next]),
        ];
    }

    /**
     * The automatic backup a new one deletes because the slots are full (docs/adr/0074 §1).
     *
     * @param array<string, mixed> $backup id, label, created_at
     * @return array{id: string, warning: string, confirm: string}
     */
    private function presentReplaced(array $backup): array
    {
        $label = isset($backup['label']) && is_string($backup['label']) && $backup['label'] !== '' ? $backup['label'] : $this->lang->get('backup_scheduled');
        $time = isset($backup['created_at']) && is_string($backup['created_at']) ? self::panelTime($backup['created_at']) : '';
        // The label last: it is the customer's text and may hold a placeholder.
        $warning = $this->lang->get('backup_replaces', ['time' => $time, 'label' => $label]);

        return ['id' => (string) $backup['id'], 'warning' => $warning, 'confirm' => $warning . ' ' . $this->lang->get('backup_replaces_confirm')];
    }

    /**
     * The copies of a backup worth showing: those that can be downloaded and
     * the latest of each target, not the ones deleted since.
     *
     * @param list<array<string, mixed>> $exports latest first
     * @return list<array<string, mixed>>
     */
    private function presentExports(array $exports): array
    {
        $shown = [];
        $seen = [];

        foreach ($exports as $export) {
            $status = isset($export['status']) && is_string($export['status']) ? $export['status'] : '';
            $target = isset($export['target']) && is_array($export['target']) ? $export['target'] : [];
            $targetId = isset($target['id']) ? (string) $target['id'] : '';
            $expires = isset($export['expires_at']) && is_string($export['expires_at']) ? $export['expires_at'] : '';
            $ready = $status === 'completed' && ($expires === '' || strtotime($expires) > time());
            $latest = !isset($seen[$targetId]);
            $seen[$targetId] = true;

            if (!isset($export['id']) || !($ready || ($latest && in_array($status, ['queued', 'running', 'failed'], true)))) {
                continue;
            }

            $size = isset($export['size_bytes']) ? (int) $export['size_bytes'] : 0;
            $done = isset($export['bytes_done']) ? (int) $export['bytes_done'] : 0;
            $shown[] = [
                'id' => (string) $export['id'],
                'target' => isset($target['name']) ? (string) $target['name'] : '',
                'status' => $this->lang->get('backup_export_' . $status, ['percent' => $size > 0 ? min(100, (int) floor($done * 100 / $size)) : 0]),
                'failed' => $status === 'failed',
                'ready' => $ready,
                'expires' => $ready && $expires !== '' ? $this->lang->get('backup_export_expires', ['time' => self::panelTime($expires)]) : '',
            ];
        }

        return $shown;
    }

    /**
     * The targets a backup is not being copied to right now.
     *
     * @param array<string, string> $targets
     * @param list<array<string, mixed>> $exports
     * @return list<array{id: string, name: string}>
     */
    private static function freeTargets(array $targets, array $exports): array
    {
        foreach ($exports as $export) {
            if (isset($export['status'], $export['target']['id']) && in_array($export['status'], ['queued', 'running'], true)) {
                unset($targets[(string) $export['target']['id']]);
            }
        }

        $free = [];

        foreach ($targets as $id => $name) {
            $free[] = ['id' => (string) $id, 'name' => $name];
        }

        return $free;
    }

    /**
     * @param array<string, mixed> $usage
     * @return array<string, mixed>
     */
    public function presentUsageData(array $usage, string $range): array
    {
        $ranges = ['day', 'week', 'month', 'year'];
        $range = in_array($range, $ranges, true) ? $range : 'day';
        $points = isset($usage['points']) && is_array($usage['points']) ? array_values($usage['points']) : [];
        $buckets = isset($usage['traffic']['buckets']) && is_array($usage['traffic']['buckets']) ? array_values($usage['traffic']['buckets']) : [];
        $interval = isset($usage['traffic']['interval']) && in_array($usage['traffic']['interval'], ['hour', 'day', 'period'], true) ? (string) $usage['traffic']['interval'] : 'day';
        $from = isset($usage['from']) ? (string) $usage['from'] : '';
        $to = isset($usage['to']) ? (string) $usage['to'] : '';
        $seconds = isset($usage['interval_seconds']) ? max(1, (int) $usage['interval_seconds']) : 300;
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
            return self::bytes((int) $value);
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
     * @param array<string, mixed> $firewall
     * @param list<array<string, mixed>> $rulesets
     * @return array<string, mixed>
     */
    public function presentFirewall(array $firewall, array $rulesets): array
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
     * @param array<string, mixed> $app
     * @return array<string, mixed>
     */
    public function presentApp(array $app): array
    {
        return [
            'id' => (string) $app['id'],
            'name' => (string) $app['name'],
            'description' => $this->text(isset($app['description']) ? $app['description'] : null, ''),
            'inputs' => $this->presentInputs(isset($app['inputs']) && is_array($app['inputs']) ? $app['inputs'] : []),
            'paid' => isset($app['billing']) && $app['billing'] === 'paid',
            'buy' => isset($app['entitled']) && $app['entitled'] === false,
            'licence_required' => isset($app['license']) && $app['license'] === 'external',
        ];
    }

    /**
     * @param list<array<string, mixed>> $listed
     * @return list<array<string, mixed>>
     */
    public function presentOrderApps(array $listed): array
    {
        $apps = [];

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
     * @param array<string, mixed> $installation
     * @param list<array<string, mixed>> $runs
     * @return array<string, mixed>
     */
    public function presentInstallation(array $installation, array $runs = []): array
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
     * @param array<string, mixed> $server
     * @return array{used: string, quota: string|null, percent: int|null, over: bool, notice: string|null, summary: string, details: string, resets: string}|null
     */
    public function presentTraffic(array $server, Lang $lang): ?array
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

        $over = $quota > 0 && $used >= $quota;
        // The lower port speed Proxmotion gave it over its quota (docs/adr/0087); an older panel sends none.
        $speed = isset($traffic['throttled_mbps']) ? (int) $traffic['throttled_mbps'] : 0;
        $notice = $over ? $lang->get('traffic_over') : null;

        if ($speed > 0) {
            $notice = $lang->get('traffic_slowed', ['speed' => $speed, 'date' => $resets]);
        }

        return [
            'used' => $replace['used'],
            'quota' => $quota > 0 ? $replace['quota'] : null,
            'percent' => $percent,
            'over' => $over,
            'notice' => $notice,
            'summary' => $lang->get($quota > 0 ? 'traffic_of_quota' : 'traffic_no_limit', $replace),
            'details' => $lang->get('traffic_details', $replace),
            'resets' => $resets,
        ];
    }

    public function addonsUrl(): string
    {
        return 'cart.php?gid=addons&pid=' . rawurlencode((string) $this->serviceId);
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array{type: string, fingerprint: string, comment: string, public_key: string}>
     */
    public static function sshKeyList(array $data): array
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
     * @param list<array{type: string, fingerprint: string, comment: string, public_key: string}> $keys
     */
    public static function sshKeysStateHash(array $keys): string
    {
        return hash('sha256', (string) json_encode(array_column($keys, 'public_key')));
    }

    /**
     * @param array<string, mixed> $firewall
     */
    public static function policyOf(array $firewall): string
    {
        return isset($firewall['default_policy']) && $firewall['default_policy'] === 'drop' ? 'drop' : 'accept';
    }

    /**
     * @param array<string, mixed> $firewall
     * @return list<array<string, string|null>>
     */
    public static function firewallRules(array $firewall): array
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
     * @param list<array<string, mixed>> $rules
     */
    public static function firewallStateHash(string $policy, array $rules): string
    {
        return hash('sha256', (string) json_encode(['policy' => $policy, 'rules' => $rules]));
    }

    /**
     * @param array<string, mixed> $server
     * @return list<array{address: string, version: int, ptr: string|null}>
     */
    public static function addressesOf(array $server): array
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

    public static function panelTime(string $iso): string
    {
        return substr(str_replace('T', ' ', $iso), 0, 16);
    }

    /**
     * A UTC time of the API in WHMCS's time zone, with its offset; '' when it is not a time.
     */
    public static function localTime(string $iso): string
    {
        $time = preg_match('/^\d{4}-\d{2}-\d{2}T/', $iso) === 1 ? strtotime($iso) : false;

        return $time === false ? '' : date('Y-m-d H:i (P)', $time);
    }

    public static function dateOf(string $time): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $time, $match) === 1 ? $match[0] : '';
    }

    public static function bytes(int $bytes): string
    {
        $bytes = max(0, $bytes);

        if ($bytes < 1000000000) {
            return (int) round($bytes / 1000000) . ' MB';
        }

        $value = $bytes >= 1000000000000 ? $bytes / 1000000000000 : $bytes / 1000000000;

        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.') . ($bytes >= 1000000000000 ? ' TB' : ' GB');
    }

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

    /**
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
                'time' => preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/', $time, $match) === 1 ? $match[1] . ' ' . $match[2] : $time,
            ])];
        }

        return ['allowed' => true, 'message' => $this->lang->get('reinstalls_left', $replace)];
    }

    /**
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
            'reason' => isset($server['suspension_reason']) && is_string($server['suspension_reason']) ? $server['suspension_reason'] : null,
        ];
    }

    /**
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
     * @param array<string, mixed> $run
     * @param list<array<string, mixed>> $actions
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
     * @param array<string, mixed> $item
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
}
