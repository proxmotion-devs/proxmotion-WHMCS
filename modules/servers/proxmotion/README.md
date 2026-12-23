# Proxmotion module for WHMCS

A server module for **WHMCS 8 and 9** (PHP 7.2 or newer). WHMCS orders, suspends
and terminates VPS on Proxmotion, and customers manage their server in the WHMCS
client area. The module is a thin client of the Proxmotion billing API v1
([`docs/api/openapi.yaml`](https://github.com/proxmotion-devs/proxmotion/blob/main/docs/api/openapi.yaml) in the Proxmotion repository); Proxmotion does the work.

## What it does

| WHMCS | Proxmotion |
|---|---|
| Create | Orders the server (package, location, OS, hostname, password, SSH key, configurable options). The hostname is the service's domain; without a valid one, a location with a hostname template in Proxmotion names the server (e.g. `ip-203-0-113-10.example.com`) and the service's domain follows, otherwise it is `vps<service id>`. Installation runs in Proxmotion; the client area shows the progress. Running Create again for a service that has a server changes nothing. |
| Suspend / Unsuspend | Stops / starts the server (the WHMCS suspension reason is passed on) |
| Terminate | Deletes the server and its disks; the addresses are released |
| Change Password | Sets the service password as the root password (at least 12 characters) |
| Change Package | Upgrades and downgrades: the new product's package and configurable options, with the same rules as ordering. CPU and memory take effect at the server's next restart (the client area says so) unless *Restart after upgrades* is on. The disk only grows. Additional IP addresses come from Proxmotion's pools; with fewer, the newest extra ones are released. |
| Client area | Status, power state, IP addresses with reverse DNS, hostname change (the service domain follows), start / shut down / reboot / force stop, browser console, root password reset, reinstall, the month's traffic against the quota and why Proxmotion suspended the server, usage charts (see [Usage history](#usage-history)) |
| Admin area | Server status (and why Proxmotion suspended it), addresses and the month's traffic on the service page, a link to the server in Proxmotion, power and password buttons |
| Usage update | WHMCS's daily cron writes each service's traffic of the month and its quota into its usage statistics (see [Traffic](#traffic)) |

The service password: when it has at least 12 characters, it becomes the root
password. Otherwise Proxmotion generates one and the module stores it on the
service. A password reset in the client area stores the new password there as well.

## Installation

You need Proxmotion 1.0.8 or newer for everything described here (sections an older one does
not know stay hidden), a panel address with a valid TLS certificate that both your WHMCS
server and your customers can open, and PHP's curl extension on the WHMCS server.

1. Download this repository (*Code → Download ZIP* on GitHub, or `git clone`) and copy its
   folder `modules/servers/proxmotion` into `modules/servers/` of your WHMCS, so that
   `<your WHMCS>/modules/servers/proxmotion/proxmotion.php` exists. Nothing else of the
   repository belongs on the WHMCS server.
2. In Proxmotion: *Admin → Billing systems* → add a billing system (e.g. "WHMCS"),
   then **Create token** with all scopes. Optionally limit it to your WHMCS server's
   IP address. Copy the token: it is shown once.

   | Scope | Without it |
   |---|---|
   | `catalog:read` | The product settings list no packages, locations and OS templates |
   | `servers:read` | Nothing works |
   | `servers:write` | No orders, suspensions or customer actions |
   | `servers:secrets` | No console, no backup downloads, and generated root passwords do not reach WHMCS |
   | `apps:secrets` | Installed apps show without their passwords and files |

3. In WHMCS: *System Settings → Servers → Add New Server*:
   - **Module:** Proxmotion
   - **Hostname:** your panel's hostname, e.g. `panel.example.com`. It must be the
     address customers open, the one in Proxmotion's `APP_URL` (with its port, if any):
     the module sends customers only to that address
   - **Password:** the API token (`pmx_…`); the username can stay empty
   - **Secure:** checked (the panel must have a valid TLS certificate)
   - **Test Connection** must succeed.
4. Put the server into a server group, create a product with that group and choose the
   [module settings](#products). Press **Save Changes** on the product's *Module Settings*
   tab: WHMCS then also loads the module's `hooks.php`.
5. [Receive webhooks](#webhooks). Optional, but without them WHMCS learns of a finished or
   failed installation only when it asks.
6. Make sure WHMCS sends email and knows verified addresses: customers confirm actions such
   as a reinstall or a backup download with a code by email and cannot run them without it
   (see [Confirmation by email](#confirmation-by-email)).
7. To let customers take, download and copy backups, set them up in Proxmotion
   (see [Setting up backups](#setting-up-backups)).

**Updating:** replace the whole `modules/servers/proxmotion` folder with the new one (keep
language files you added), then press **Save Changes** once on the *Module Settings* tab of
one product so that WHMCS loads `hooks.php` again. The settings and the token stay.

## Products

*System Settings → Products/Services → (product) → Module Settings*, module **Proxmotion**:

| Setting | Meaning |
|---|---|
| Package | The Proxmotion package (CPU, memory, disk, addresses, traffic, port speed), or **No package**: the resources come from configurable options only (see below) |
| Location | Where the server is placed, unless the `location` configurable option is chosen |
| OS template | The operating system, unless the `os_template` configurable option is chosen |
| Network model | Bridged or routed; default: the first model the package allows (bridged without a package) |
| Restart after upgrades | Restart the server right away when an upgrade or downgrade changes CPU or memory |
| Paid app addons | Product addons that sell a paid app, one `<addon id>=<app id>` per line (see *Paid apps* below) |

The lists are loaded from Proxmotion with the product's server.

### Configurable options

Configurable options are matched by their **option name** (the part before `|`, e.g.
`memory_gib|Memory (GB)`). Options with other names are ignored.

| Option name | Type | Value |
|---|---|---|
| `os_template` | Dropdown | Sub-option names `<OS template id>\|<name shown>`, e.g. `0199…\|Ubuntu 24.04` |
| `location` | Dropdown | Sub-option names `<location id>\|<name shown>` |
| `network_model` | Dropdown | `bridged\|Bridged`, `routed\|Routed` |
| `app` | Dropdown | An app installed once the server has booted: sub-option names `<app id>\|<name shown>`, e.g. `wireguard\|WireGuard`, and `none\|No app` (see *Apps at order time*) |
| `cpu_cores` | Quantity / dropdown | Number of vCPUs (replaces the package's value) |
| `memory_mib`, `memory_gib` | Quantity / dropdown | Memory (replaces the package's value) |
| `disk_mib`, `disk_gib` | Quantity / dropdown | Disk size |
| `ipv4_count`, `ipv6_count` | Quantity / dropdown | Number of addresses |
| `port_speed_mbps` | Quantity / dropdown | Port speed |
| `traffic_gb` | Quantity / dropdown | Monthly traffic in GB (10⁹ bytes) |
| `snapshots`, `backups` | Quantity / dropdown | How many snapshots and backups the server may have (0: none; Proxmotion docs/adr/0051) |
| `extra_<any of the above>` | Quantity / dropdown | **Added** to the package's value, e.g. `extra_memory_gib` with 2 adds 2 GB, `extra_ipv4_count` adds addresses |

The ids of OS templates and locations are listed by `GET /api/v1/os-templates` and
`GET /api/v1/locations`, and shown in the Proxmotion admin panel.

Resources stay within the limits of the Proxmotion admin form; a server needs at least
one address. The same options apply to upgrades and downgrades (*Upgrade/Downgrade
Options* in WHMCS): WHMCS then runs Change Package with the new values.

**Products without a package** (Package: *No package*) get all resources from
configurable options: `cpu_cores`, `memory_mib`/`memory_gib` and `disk_mib`/`disk_gib`
are required (the order fails with a readable error otherwise); addresses default to
one IPv4 address (`ipv4_count`, `ipv6_count` to change it); port speed and traffic are
unlimited unless given. `extra_*` options need a package and are refused here. The IP
addresses always come from Proxmotion's IP pools of the location.

### SSH key

Add a product custom field named `ssh_key|SSH public key` (text area, show on order
form). Its value is installed for root.

### Apps at order time

The `app` configurable option orders an app with the server (Proxmotion docs/adr/0016
§5). Its ids are listed by `GET /api/v1/apps?mode=order` (with `os_template` for the
apps that fit an OS) and in the Proxmotion admin panel. The app is installed through the
guest agent once the server has booted; a failed install never fails the order and can be
retried from the client area. Proxmotion refuses the order with a readable error when the
app does not fit the OS template, resources or network model.

App settings come from product custom fields named `app_<input key>` (e.g. `app_port|VPN
port`, show on order form). Empty fields use the app's defaults, and fields of other apps
are left out, so one product can offer several apps. A paid app ordered this way is
granted with the order.

## Client area

The module replaces the product details overview. Texts are in the customer's
language when the module has it (`lang/english.php`, `lang/turkish.php`); other
languages fall back to English. Add a language by copying `lang/english.php`
to `lang/<WHMCS language name>.php` and translating it.

The **console** opens in a new tab through a link that is valid for 60 seconds and
works once; it opens only this server's console.

### Maintenance

While customer maintenance is on in Proxmotion (*Panel settings → General*, its
docs/adr/0078), the overview shows a notice with the administrators' message (as plain
text) and the end of the maintenance in WHMCS's time zone, and its buttons are disabled.
Only cancelling a running app script stays possible, as Proxmotion allows it. The rest of
the page still shows. Proxmotion refuses customer actions meanwhile, so one started from a
page opened earlier changes nothing and shows the same notice. Creating, suspending,
unsuspending, terminating and upgrading services keeps working. While the panel itself is
down for an upgrade, the notice replaces the server details, and WHMCS's own commands fail
with Proxmotion's message until it is back. Not tried in a real WHMCS yet.

### Confirmation by email

Actions that destroy data or change who can reach the server need a code the customer gets
by email (Proxmotion docs/adr/0075): reinstall, restart and force stop, root password reset
and change, restoring, deleting and downloading a backup, rolling back to and deleting a
snapshot, adding and deleting SSH keys, uninstalling, upgrading and running actions of an
app, and firewall changes that can close something (blocking the rest, block rules, deleting
an allow rule, moving an allow rule past a block rule, rule sets). Administrators, WHMCS's
API and its cron need no code.

- The code has eight digits, is valid for 5 minutes and for exactly the action and values it
  was asked for, and allows 5 attempts. A new one can be sent after a minute, at most 5 an
  hour per service, 10 per session and 20 per address.
- WHMCS sends it with `SendEmail` as a product email to the client. **If WHMCS cannot send
  email, these actions do not run.** Contacts who receive product emails get a copy: take
  that right from contacts who must not confirm such actions.
- The address must be verified in WHMCS. With *Enable Email Verification* off (*General
  Settings → Security*) WHMCS does not know which addresses are, and the module uses the
  client's address as it is. Switch it on, and consider locking the email address field
  (*Locked Client Profile Fields*), so that nobody in a stolen session changes it first.
- The email is kept out of the client's email history, where a stolen session could read it
  (`hooks.php`, `EmailPreLog`). If a copy cannot be removed, the action does not run.
- Codes, passwords and addresses are never stored, only keyed hashes in
  `mod_proxmotion_challenges`, for at most a day after the next code is asked for. What was
  requested, refused, verified and dispatched is in the activity log.
- After WHMCS's own *Change Password* form, the customer enters the new password once more
  together with the code.
- WHMCS's two-factor authentication is not used: WHMCS documents no way for a module to ask
  for a fresh second factor.

This was not tried in a real WHMCS yet.

### Traffic

Proxmotion counts each server's traffic per month (from the *traffic reset day* of its
*Panel settings*, incoming and outgoing together unless set otherwise; see ADR 0039 in the
Proxmotion repository). The overview shows the month's traffic against the quota with a
bar, what the server received and sent, and the day the count starts again. Units are
decimal like the `traffic_gb` option: 1 GB is 10⁹ bytes.

When Proxmotion suspended the server itself, the overview says why: over its traffic
quota it is unsuspended automatically when the next month starts or when the quota is
raised; over a usage limit (CPU, memory, disk or network) the customer is asked to contact
support. A suspension by WHMCS is not explained again. Suspending such a service in WHMCS
makes the suspension WHMCS's, so Proxmotion no longer lifts it.

### Usage history

The overview of an active or suspended server charts its CPU and network use and its
traffic over the last 24 hours, 7 days, 30 days or 12 months (`GET /servers/{id}/usage`,
ADR 0050). The range is a link (`pmxrange` in the address); the charts are SVG drawn by
the module, with each value shown on hover, and need no JavaScript. With a Proxmotion
before usage history the section is left out.

**Usage update:** `proxmotion_UsageUpdate` runs with WHMCS's daily cron when its usage
statistics update is enabled in the automation settings, once per WHMCS server of this module. It reads every server of the billing system from
`GET /servers` (all pages) and writes the counted traffic of the month to `bwusage` and the
quota to `bwlimit` (MB, 1 MB = 10⁶ bytes; 0 = no limit) of the service whose id is the
server's `external_id` and that belongs to that WHMCS server. Terminated servers, services of
other WHMCS servers and disk usage are left alone. WHMCS can then show bandwidth usage and bill
overages from these values. Not run in a real WHMCS yet.

### Apps

Active servers show their installed apps and the apps that fit the server
(Proxmotion's App Marketplace: OpenVPN, WireGuard, Docker, …), each with a small form
for its settings. Installing takes a few minutes inside the server; the customer
reloads the page to see the progress, and can try a failed installation again. One app
installs at a time.

Outputs of installed apps (VPN client profiles, addresses) are fetched from Proxmotion
whenever the page is shown and files are downloaded through the module; nothing is
stored in WHMCS, and the module log masks them. They need a token with the
`apps:secrets` scope; without it, the apps are listed without outputs.

Installed apps also offer their **actions** (e.g. adding, revoking or listing VPN
clients), each with a small form, and **Uninstall** when the app has an uninstall
script (asked to confirm). The latest runs show with their status, error and outputs (a
new client's profile is downloaded from the run), fetched on demand like the install
outputs and masked in the module log. One action runs at a time per app; the page shows
its result once Proxmotion has read it (about a minute).

When Proxmotion has a newer version of an installed app that can upgrade it, the app
offers **Upgrade to <version>** (asked to confirm), with a field for each setting the
new version adds. The app keeps its data and settings; if the upgrade fails, it keeps
its current version and shows *Upgrade failed*, and it can be upgraded again or
uninstalled.

The **reinstall** form can bring an app with the new system: it lists the apps that fit
the server, that it may install and that need no setting without a default (they are
installed with their defaults). Proxmotion checks the app again against the chosen OS.

### Firewall

Active servers show their **firewall** (Proxmotion docs/adr/0035): its inbound rules in
order, which always apply, whether everything else is allowed or blocked, and the ports
its apps open. The customer switches between allowing and blocking everything else
(blocking asks to confirm), adds a rule (allow or block, TCP, UDP, ICMP or any, a port or range
such as `1000-2000`, a source address or network, a comment), moves rules up and down,
deletes them, and applies a **rule set** the administrators prepared in Proxmotion (in
place of their rules or after them). Switched to blocking without a rule that allows
anything, it lets SSH (Linux) or RDP (Windows) in. Every change reads the current rules from
Proxmotion first and sends the whole list back with an `Idempotency-Key`; Proxmotion
checks the rules and the module shows its message when one is wrong. Nothing is stored in
WHMCS. Changes take a few seconds to reach the server; the console works even when the
firewall locks the customer out.

### Snapshots

Active servers whose package (or `snapshots` option) allows snapshots list them in a
**Snapshots** section (Proxmotion docs/adr/0051): label and time, *Roll back* and *Delete*,
each with a confirmation, and a form to take one with an optional label while slots are
free (custom action `Snapshots` with `op` take, rollback or delete). A rollback takes the
disk back to that moment and Proxmotion puts its own settings back; the root password then
is the one of that time, so the customer resets it. Proxmotion's message is shown when a
server is full or cannot have snapshots. Hidden with a Proxmotion without snapshots, or when it answers with an error (the rest of the page still shows).

### Backups

Active servers whose package (or `backups` option) allows backups list them in a
**Backups** section (Proxmotion docs/adr/0051 §4): label, time, size and operating system,
*Restore* and *Delete*, each with a confirmation, and a form to take one with an optional
label while slots are free (custom action `Backups` with `op` take, restore, delete or
export).
Backups are full copies on separate storage made by Proxmox; they survive reinstalls, and a
backup of a large server can take a long time, during which the server takes no other
action. A restore replaces the whole disk and deletes the snapshots; the operating system
and root password become those of the backup, so the customer resets the password. A backup
the server can no longer reach (after Proxmotion's administrators moved it) shows the reason
instead of *Restore*. Proxmotion's message is shown when a server is full or has no backup
storage. Hidden with a Proxmotion without backups, or when it answers with an error.

When the package (or Proxmotion's administrators) back the server up every day, week or month
(Proxmotion docs/adr/0051 §6), the section says so with the time of the next one, and
backups taken that way without a label are listed as *Automatic backup*. Once the slots are
full, each automatic backup replaces the oldest automatic one; backups the customer took are
never deleted automatically. The schedule is set in Proxmotion, not in WHMCS.

When every slot is taken and the oldest automatic backup can make room, the customer may
still take one (Proxmotion docs/adr/0074): the section names the backup that will be deleted
and asks for a confirmation. The module reads the list again before it asks for the backup
and does nothing when another one would be deleted by then.

*Download* sends the browser to a link of Proxmotion that works once within 60 seconds
(custom action `DownloadBackup`; the API token needs `servers:secrets`, as for the console).
The archive comes straight from the panel, so customers must reach its address, or the
*Address for downloads* set in Proxmotion (*Panel settings → Backups*, docs/adr/0086). With export
targets set up in Proxmotion, *Copy* copies a backup to one of them; the section shows the
progress and offers the finished copy for download until it expires. Copies are read for the
10 newest backups, one request each. Links are masked in the module log. Not tried in a real
WHMCS yet.

#### Setting up backups

All of this is set in Proxmotion; WHMCS needs nothing but the token with `servers:secrets`.

- **Taking and restoring:** mark a storage *Use for backups* on the cluster's page and give
  the package backup slots (or order them with the `backups` option).
  A server gets its slots when it is ordered or changed: after raising a package's slots,
  run **Change Package** once on the admin page of each service that already has a server.
- **Downloading:** the panel must be able to read the archives. Set up and **Test** the
  *Backup reader* of that storage, as Proxmotion's
  [guide on backup exports](https://github.com/proxmotion-devs/proxmotion/blob/main/docs/guides/backup-exports.md)
  describes. Until then the backups show without *Download*. Backups on a Proxmox Backup
  Server can be downloaded once their reader is set up, but not copied.
- **Copying:** the reader as above, then add a *Backup target*, enable it for customers and
  select it in the package. Without one, *Copy* is not offered.

### SSH keys

Active servers list the **SSH keys** Proxmotion manages for root (Administrator on Windows)
(Proxmotion docs/adr/0049): the keys of the order or the last reinstall and those added
since, by comment, type and fingerprint. The customer pastes a public key (or several, one
per line) to add it and deletes keys (with a confirmation); a deleted key is removed from
the server. Every change reads the current keys from Proxmotion first and sends the whole
list back with an `Idempotency-Key` (custom action `SshKeys`); Proxmotion checks the keys
and the module shows its message when one is wrong. Keys the customer added inside the
server are not listed and stay. Nothing is stored in WHMCS. The section is hidden with a
Proxmotion that does not manage keys yet.

A **reinstall** keeps the server's keys; a key typed into the reinstall form is added to
them (the module reads the current keys and sends them with it). With a Proxmotion that
does not manage keys yet, the typed key is the new system's only key, as before.

### Paid apps

Apps marked paid in Proxmotion (Proxmotion docs/adr/0019) are installed later only when
the server has the right to them. Sell one as a **product addon** and map it in the module
setting *Paid app addons*, one `<addon id>=<app id>` per line (e.g. `12=cpanel`). When
WHMCS activates the addon (`AddonActivation` hook in `hooks.php`), the module grants the
app to the service's server; when the addon is cancelled or terminated (`AddonCancelled`,
`AddonTerminated`), the right is revoked: new installs stop, an installed copy stays.
Each grant and revoke is written to the activity log, also when it fails. Paid apps
without the right show a **Buy** button that opens the service's addons in the cart, and
apps with a separately sold licence (cPanel, Plesk) say so. Ordering a server with a paid
app through the `app` option grants it as well.

Once Proxmotion has accepted a new server, `CreateAccount` succeeds even when a later step
fails (granting an addon active while the service was pending, fetching Proxmotion's root
password): the failure goes to the activity log, and running *Create* again grants the
addons that are still missing.

## Webhooks

Without webhooks, WHMCS only learns what happens to a server when it asks
(the client area, the admin service page). With them, Proxmotion tells WHMCS when
a task finishes, also for operations an administrator started in Proxmotion.

1. In Proxmotion: *Admin → Billing systems* → your billing system → **Add webhook**:
   - **URL:** `https://<your WHMCS>/modules/servers/proxmotion/webhook.php`
     (your WHMCS system URL followed by `modules/servers/proxmotion/webhook.php`)
   - **Events:** `server.provisioned`, `server.suspended`, `server.unsuspended`,
     `server.terminated`, `server.failed` (the others are only logged)
   - Copy the **signing secret** (`whsec_…`): it is shown once.
2. In WHMCS: *System Settings → Servers* → the Proxmotion server → **Access Hash**:
   paste the signing secret. Keep the API token in the **Password** field. If several
   WHMCS servers point to the same billing system, give each the same secret.
3. In Proxmotion, **Send test event**: the delivery log must show `200`, and
   *Utilities → Logs → Module Log* in WHMCS a `webhook ping` entry.

The receiver checks the signature, refuses requests signed more than 5 minutes
ago (keep the clocks of both servers in sync, e.g. with NTP) and ignores repeats of
an event. It acts only on services of the Proxmotion server whose secret signed the
event (the service id is the server's `external_id`):

| Event | In WHMCS |
|---|---|
| `server.provisioned` | A *Pending* service becomes *Active*; the domain follows the server's hostname |
| `server.suspended` / `server.unsuspended` | The service becomes *Suspended* / *Active*, if the server still is (events can arrive late, so the module asks Proxmotion first). A suspension WHMCS itself started changes nothing more. |
| `server.terminated` | The service is **not** changed: an email to administrators and an activity log entry say that it is still billed. Terminate or cancel it in WHMCS if it should not be. |
| `server.failed` | An email to administrators (WHMCS *account* notifications) and an activity log entry with the error |
| others | Logged only |

Every event is written to the module log (the secret masked). Status changes and
notifications also appear in the activity log. Seen event ids are kept for a week in
the table `mod_proxmotion_webhook_events`, which the receiver creates on its first
event. When Proxmotion cannot be reached to check a server's state, the receiver
answers `503` and Proxmotion sends the event again later.

## Troubleshooting

- *Utilities → Logs → Module Log*: every API call is logged. The token and root
  passwords are masked.
- "This token does not have the … scope": create a token with all scopes.
- "Unauthenticated.": the token is wrong, revoked or expired.
- "This token may not be used from your address.": add the WHMCS server's address
  to the token in Proxmotion.
- Webhook deliveries fail with `401`: the access hash of the WHMCS server is not the
  endpoint's current signing secret (it changes when it is replaced in Proxmotion).
  With `400` and "too old": the clocks of WHMCS and Proxmotion differ.
- The console or a backup download could not be opened: the module log has a
  `panel link` entry with the address of the link when it differs from the WHMCS server's
  hostname, port or *Secure* setting. Set them to the address in Proxmotion's `APP_URL`.
- No code arrives by email: send WHMCS's own test email first, then check that the client's
  address is verified (*Enable Email Verification*). The activity log says what was asked for.
- 404 for a server: each billing system only sees its own servers; the service
  must have been created through this billing system's token (or assigned to the
  billing system in Proxmotion).
