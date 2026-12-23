{* Proxmotion: server overview in the WHMCS client area. Texts: lang/<language>.php ({$pmx.lang}). *}
{assign var="pmxAction" value="clientarea.php?action=productdetails&id={$serviceid}&modop=custom&a="}

{function name="pmx_app_inputs" inputs=[] prefix="pmx"}
    {foreach from=$inputs item=input}
        <div class="form-group">
            {if $input.type == 'boolean'}
                <input type="hidden" name="inputs[{$input.key|escape}]" value="0">
                <label><input type="checkbox" name="inputs[{$input.key|escape}]" value="1"{if $input.default == '1'} checked{/if}> {$input.label|escape}</label>
            {else}
                <label for="{$prefix|escape}-{$input.key|escape}">{$input.label|escape}</label>
                {if $input.type == 'enum'}
                    <select id="{$prefix|escape}-{$input.key|escape}" name="inputs[{$input.key|escape}]" class="form-control">
                        {foreach from=$input.options item=option}
                            <option value="{$option|escape}"{if $option === $input.default} selected{/if}>{$option|escape}</option>
                        {/foreach}
                    </select>
                {else}
                    <input id="{$prefix|escape}-{$input.key|escape}" name="inputs[{$input.key|escape}]" class="form-control" value="{$input.default|escape}" autocomplete="off"
                        type="{if $input.type == 'password'}password{elseif $input.type == 'integer' || $input.type == 'port'}number{elseif $input.type == 'email'}email{elseif $input.type == 'url'}url{else}text{/if}"
                        {if $input.min !== null} min="{$input.min|escape}"{/if}{if $input.max !== null} max="{$input.max|escape}"{/if}{if $input.required} required{/if}>
                {/if}
            {/if}
        </div>
    {/foreach}
{/function}

{function name="pmx_app_outputs" outputs=[] installationId="" runId="" wrapDiv=false}
    {foreach from=$outputs item=output}
        {if $wrapDiv}<div>{/if}
        <span class="text-muted">{$output.label|escape}:</span>
        {if $output.file}
            <a href="{$pmxAction}DownloadAppFile&amp;installation={$installationId|escape:'url'}{if $runId !== ''}&amp;run={$runId|escape:'url'}{/if}&amp;output={$output.key|escape:'url'}">{$pmx.lang.app_download|escape} ({$output.filename|escape})</a>
        {elseif $output.url}
            <a href="{$output.value|escape}" target="_blank" rel="noopener noreferrer">{$output.value|escape}</a>
        {else}
            <code>{$output.value|escape}</code>
        {/if}
        {if $wrapDiv}</div>{/if}
    {/foreach}
{/function}

{* Customer actions are paused during maintenance (docs/adr/0078); Proxmotion refuses them as well. *}
{if $pmx.maintenance}{assign var="pmxPaused" value=" disabled"}{else}{assign var="pmxPaused" value=""}{/if}

<div class="proxmotion">
    {if $pmx.maintenance}
        <div class="alert alert-warning">
            {$pmx.maintenance.notice|escape}
            {if $pmx.maintenance.message}<br>{$pmx.maintenance.message|escape|nl2br}{/if}
        </div>
    {/if}

    {if $pmx.verification}
        {* The action again, with the emailed code (docs/adr/0075). *}
        <div class="panel panel-default card" id="pmx-verification"><div class="panel-body card-body">
            <h4>{$pmx.lang.verify_title|escape}</h4>
            <p>{$pmx.verification.message|escape}</p>
            <form method="post" action="{$pmxAction}{$pmx.verification.action|escape:'url'}" autocomplete="off">
                <input type="hidden" name="token" value="{$token}">
                {foreach from=$pmx.verification.fields key=name item=value}
                    <input type="hidden" name="{$name|escape}" value="{$value|escape}">
                {/foreach}
                {if $pmx.verification.password}
                    <div class="form-group">
                        <label for="pmx-new-password">{$pmx.lang.verify_password|escape}</label>
                        <input type="password" id="pmx-new-password" name="new_password" class="form-control" required autocomplete="new-password">
                    </div>
                {/if}
                {if $pmx.verification.challenge}
                    <input type="hidden" name="pmx_challenge" value="{$pmx.verification.challenge|escape}">
                    <div class="form-group">
                        <label for="pmx-code">{$pmx.lang.verify_code|escape}</label>
                        <input type="text" id="pmx-code" name="pmx_code" class="form-control" inputmode="numeric" maxlength="12"{if !$pmx.verification.password} required{/if} autofocus autocomplete="one-time-code">
                    </div>
                    <button type="submit"{$pmxPaused} class="btn btn-primary">{$pmx.lang.verify_submit|escape}</button>
                {/if}
                <button type="submit"{$pmxPaused} name="pmx_resend" value="1"{if !$pmx.verification.password} formnovalidate{/if} class="btn btn-default">{$pmx.lang.verify_resend|escape}</button>
            </form>
        </div></div>
    {/if}

    {if $pmx.error}
        <div class="alert alert-warning">{$pmx.error|escape}</div>
    {elseif $pmx.server}
        {assign var="server" value=$pmx.server}

        {if $server.busy}
            <div class="alert alert-info">{$pmx.lang.busy|escape}</div>
        {/if}

        {if $server.rebootRequired}
            <div class="alert alert-warning">{$pmx.lang.reboot_required|escape}</div>
        {/if}

        {if $server.suspension}
            <div class="alert alert-danger">
                {$server.suspension.message|escape}
                {if $server.suspension.reason}<br><small>{$server.suspension.reason|escape}</small>{/if}
            </div>
        {/if}

        <div class="row">
            <div class="col-sm-6">
                <table class="table table-condensed">
                    <tr>
                        <th>{$pmx.lang.hostname|escape}</th>
                        <td>
                            {if $server.active}
                                <form method="post" action="{$pmxAction}ChangeHostname" class="form-inline">
                                    <input type="hidden" name="token" value="{$token}">
                                    <input type="text" name="hostname" class="form-control input-sm" value="{$server.hostname|escape}" required>
                                    <label class="checkbox-inline" title="{$pmx.lang.hostname_reboot_hint|escape}"><input type="checkbox" name="reboot" value="1"> {$pmx.lang.hostname_reboot|escape}</label>
                                    <button type="submit"{$pmxPaused} class="btn btn-default btn-sm">{$pmx.lang.change_hostname|escape}</button>
                                </form>
                            {else}
                                <code>{$server.hostname|escape}</code>
                            {/if}
                        </td>
                    </tr>
                    <tr>
                        <th>{$pmx.lang.status|escape}</th>
                        <td>{$server.statusLabel|escape}</td>
                    </tr>
                    {if $server.active}
                        <tr>
                            <th>{$pmx.lang.power|escape}</th>
                            <td>
                                <span class="label {if $server.power == 'running'}label-success{else}label-default{/if}">{$server.powerLabel|escape}</span>
                            </td>
                        </tr>
                    {/if}
                    {if $server.os}
                        <tr>
                            <th>{$pmx.lang.os|escape}</th>
                            <td>{$server.os|escape}</td>
                        </tr>
                    {/if}
                    {if $server.location}
                        <tr>
                            <th>{$pmx.lang.location|escape}</th>
                            <td>{$server.location|escape}</td>
                        </tr>
                    {/if}
                    <tr>
                        <th>{$pmx.lang.resources|escape}</th>
                        <td>{$server.cpu|escape} · {$server.memory|escape} · {$server.disk|escape}</td>
                    </tr>
                    {if $server.traffic}
                        <tr>
                            <th>{$pmx.lang.traffic|escape}</th>
                            <td>
                                {$server.traffic.summary|escape}
                                {if $server.traffic.quota}
                                    <div class="progress" style="margin: 5px 0;">
                                        <div class="progress-bar {if $server.traffic.over}progress-bar-danger{elseif $server.traffic.percent >= 80}progress-bar-warning{else}progress-bar-success{/if}" role="progressbar" aria-valuenow="{$server.traffic.percent}" aria-valuemin="0" aria-valuemax="100" style="width: {$server.traffic.percent}%;"></div>
                                    </div>
                                {/if}
                                {if $server.traffic.notice}<div class="text-danger">{$server.traffic.notice|escape}</div>{/if}
                                <small class="text-muted">{$server.traffic.details|escape}</small>
                            </td>
                        </tr>
                    {/if}
                </table>
            </div>

            <div class="col-sm-6">
                <h4>{$pmx.lang.addresses|escape}</h4>
                <table class="table table-condensed">
                    {foreach from=$server.addresses item=address}
                        <tr>
                            <td><code>{$address.address|escape}</code></td>
                            <td>
                                {if $server.active}
                                    <form method="post" action="{$pmxAction}SetRdns" class="form-inline">
                                        <input type="hidden" name="token" value="{$token}">
                                        <input type="hidden" name="address" value="{$address.address|escape}">
                                        <input type="text" name="hostname" class="form-control input-sm" value="{$address.ptr|escape}" placeholder="{$pmx.lang.reverse_dns|escape}" title="{$pmx.lang.reverse_dns_hint|escape}">
                                        <button type="submit"{$pmxPaused} class="btn btn-default btn-sm">{$pmx.lang.set_reverse_dns|escape}</button>
                                    </form>
                                {elseif $address.ptr}
                                    {$address.ptr|escape}
                                {/if}
                            </td>
                        </tr>
                    {/foreach}
                </table>
            </div>
        </div>

        {if $pmx.usage}
            {* Usage history (docs/adr/0050); the charts are SVG built by the module from numbers. *}
            {assign var=usage value=$pmx.usage}
            <h4>{$pmx.lang.usage_history|escape}</h4>
            <div class="btn-group btn-group-sm" role="group" style="margin-bottom: 10px;">
                {foreach from=$usage.ranges item=usageRange}
                    <a href="clientarea.php?action=productdetails&amp;id={$serviceid}&amp;pmxrange={$usageRange.value|escape:'url'}" class="btn {if $usageRange.active}btn-primary{else}btn-default{/if}">{$usageRange.label|escape}</a>
                {/foreach}
            </div>
            {if $usage.empty}
                <p class="text-muted">{$pmx.lang.usage_none|escape}</p>
            {else}
                <div class="row">
                    <div class="col-sm-6">
                        <h5>{$pmx.lang.usage_cpu|escape}</h5>
                        {$usage.cpu}
                    </div>
                    <div class="col-sm-6">
                        <h5>
                            {$pmx.lang.usage_network|escape}
                            <small><span style="color: #2a78d6;">&#9632;</span> {$pmx.lang.usage_in|escape} <span style="color: #eb6834;">&#9632;</span> {$pmx.lang.usage_out|escape}</small>
                        </h5>
                        {$usage.network}
                    </div>
                </div>
                <h5>
                    {$usage.trafficTitle|escape}
                    <small><span style="color: #2a78d6;">&#9632;</span> {$pmx.lang.usage_in|escape} <span style="color: #eb6834;">&#9632;</span> {$pmx.lang.usage_out|escape}</small>
                </h5>
                {$usage.traffic}
                <p class="text-muted"><small>{$usage.trafficTotal|escape}</small></p>
            {/if}
            <hr>
        {/if}

        {if $server.active}
            <div class="btn-toolbar" role="toolbar">
                <div class="btn-group" role="group">
                    {if $server.power != 'running'}
                        <form method="post" action="{$pmxAction}Start" style="display: inline;">
                            <input type="hidden" name="token" value="{$token}">
                            <button type="submit"{$pmxPaused} class="btn btn-success">{$pmx.lang.start|escape}</button>
                        </form>
                    {else}
                        <form method="post" action="{$pmxAction}Reboot" style="display: inline;">
                            <input type="hidden" name="token" value="{$token}">
                            <button type="submit"{$pmxPaused} class="btn btn-default">{$pmx.lang.reboot|escape}</button>
                        </form>
                        <form method="post" action="{$pmxAction}Shutdown" style="display: inline;">
                            <input type="hidden" name="token" value="{$token}">
                            <button type="submit"{$pmxPaused} class="btn btn-default">{$pmx.lang.shutdown|escape}</button>
                        </form>
                        <form method="post" action="{$pmxAction}Stop" style="display: inline;" onsubmit="return confirm('{$pmx.lang.stop_confirm|escape:'javascript'|escape}');">
                            <input type="hidden" name="token" value="{$token}">
                            <button type="submit"{$pmxPaused} class="btn btn-danger">{$pmx.lang.stop|escape}</button>
                        </form>
                    {/if}
                </div>
                <div class="btn-group" role="group">
                    <form method="post" action="{$pmxAction}Console" target="_blank" rel="noopener" style="display: inline;">
                        <input type="hidden" name="token" value="{$token}">
                        <button type="submit"{$pmxPaused} class="btn btn-primary">{$pmx.lang.console|escape}</button>
                    </form>
                    <form method="post" action="{$pmxAction}ResetPassword" style="display: inline;" onsubmit="return confirm('{$pmx.lang.reset_password_confirm|escape:'javascript'|escape}');">
                        <input type="hidden" name="token" value="{$token}">
                        <button type="submit"{$pmxPaused} class="btn btn-default">{$pmx.lang.reset_password|escape}</button>
                    </form>
                </div>
            </div>

            {if $pmx.firewall}
                {assign var=firewall value=$pmx.firewall}
                <hr>
                <h4>
                    {$pmx.lang.firewall|escape}
                    {if $firewall.blocks}
                        <span class="label label-success">{$pmx.lang.firewall_blocks|escape}</span>
                    {else}
                        <span class="label label-default">{$pmx.lang.firewall_allows|escape}</span>
                    {/if}
                </h4>
                <p class="text-muted">{$pmx.lang.firewall_intro|escape}</p>
                <form method="post" action="{$pmxAction}Firewall" class="form-inline" style="margin-bottom: 10px;"{if !$firewall.blocks} onsubmit="return confirm('{$pmx.lang.firewall_block_confirm|escape:'javascript'|escape}');"{/if}>
                    <input type="hidden" name="token" value="{$token}">
                    <input type="hidden" name="op" value="policy">
                    <input type="hidden" name="state_hash" value="{$firewall.hash|escape}">
                    <input type="hidden" name="default_policy" value="{if $firewall.blocks}accept{else}drop{/if}">
                    <button type="submit"{$pmxPaused} class="btn btn-{if $firewall.blocks}default{else}primary{/if} btn-sm">{if $firewall.blocks}{$pmx.lang.firewall_allow_rest|escape}{else}{$pmx.lang.firewall_block_rest|escape}{/if}</button>
                </form>

                <table class="table table-condensed">
                    <thead>
                        <tr>
                            <th>{$pmx.lang.firewall_action|escape}</th>
                            <th>{$pmx.lang.firewall_protocol|escape}</th>
                            <th>{$pmx.lang.firewall_port|escape}</th>
                            <th>{$pmx.lang.firewall_source|escape}</th>
                            <th>{$pmx.lang.firewall_comment|escape}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        {foreach from=$firewall.rules item=rule}
                            <tr>
                                <td><span class="label label-{if $rule.allows}success{else}danger{/if}">{$rule.action|escape}</span></td>
                                <td>{$rule.protocol|escape}</td>
                                <td><code>{$rule.port|escape}</code></td>
                                <td><code>{$rule.source|escape}</code></td>
                                <td>{$rule.comment|escape}</td>
                                <td class="text-right">
                                    {if !$rule.first}
                                        <form method="post" action="{$pmxAction}Firewall" style="display: inline;">
                                            <input type="hidden" name="token" value="{$token}">
                                            <input type="hidden" name="op" value="up">
                                            <input type="hidden" name="index" value="{$rule.index|escape}">
                                            <input type="hidden" name="state_hash" value="{$firewall.hash|escape}">
                                            <button type="submit"{$pmxPaused} class="btn btn-default btn-xs">{$pmx.lang.firewall_up|escape}</button>
                                        </form>
                                    {/if}
                                    {if !$rule.last}
                                        <form method="post" action="{$pmxAction}Firewall" style="display: inline;">
                                            <input type="hidden" name="token" value="{$token}">
                                            <input type="hidden" name="op" value="down">
                                            <input type="hidden" name="index" value="{$rule.index|escape}">
                                            <input type="hidden" name="state_hash" value="{$firewall.hash|escape}">
                                            <button type="submit"{$pmxPaused} class="btn btn-default btn-xs">{$pmx.lang.firewall_down|escape}</button>
                                        </form>
                                    {/if}
                                    <form method="post" action="{$pmxAction}Firewall" style="display: inline;" onsubmit="return confirm('{$pmx.lang.firewall_delete_confirm|escape:'javascript'|escape}');">
                                        <input type="hidden" name="token" value="{$token}">
                                        <input type="hidden" name="op" value="delete">
                                        <input type="hidden" name="index" value="{$rule.index|escape}">
                                        <input type="hidden" name="state_hash" value="{$firewall.hash|escape}">
                                        <button type="submit"{$pmxPaused} class="btn btn-danger btn-xs">{$pmx.lang.firewall_delete|escape}</button>
                                    </form>
                                </td>
                            </tr>
                        {foreachelse}
                            <tr><td colspan="6" class="text-muted">{$pmx.lang.firewall_no_rules|escape}</td></tr>
                        {/foreach}
                    </tbody>
                </table>

                <form method="post" action="{$pmxAction}Firewall" class="form-inline" style="margin-bottom: 10px;">
                    <input type="hidden" name="token" value="{$token}">
                    <input type="hidden" name="op" value="add">
                    <input type="hidden" name="state_hash" value="{$firewall.hash|escape}">
                    <select name="rule_action" class="form-control input-sm" aria-label="{$pmx.lang.firewall_action|escape}">
                        <option value="accept">{$pmx.lang.firewall_allow|escape}</option>
                        <option value="drop">{$pmx.lang.firewall_block|escape}</option>
                    </select>
                    <select name="protocol" class="form-control input-sm" aria-label="{$pmx.lang.firewall_protocol|escape}">
                        <option value="tcp">TCP</option>
                        <option value="udp">UDP</option>
                        <option value="icmp">ICMP</option>
                        <option value="any">{$pmx.lang.firewall_any|escape}</option>
                    </select>
                    <input type="text" name="port" class="form-control input-sm" placeholder="{$pmx.lang.firewall_port|escape}" title="{$pmx.lang.firewall_port_hint|escape}" size="11" maxlength="11">
                    <input type="text" name="source" class="form-control input-sm" placeholder="{$pmx.lang.firewall_anywhere|escape}" title="{$pmx.lang.firewall_source_hint|escape}" maxlength="64">
                    <input type="text" name="comment" class="form-control input-sm" placeholder="{$pmx.lang.firewall_comment|escape}" maxlength="60">
                    <button type="submit"{$pmxPaused} class="btn btn-default btn-sm">{$pmx.lang.firewall_add|escape}</button>
                </form>

                {if $firewall.rulesets}
                    <form method="post" action="{$pmxAction}Firewall" class="form-inline" style="margin-bottom: 10px;" onsubmit="return confirm('{$pmx.lang.firewall_ruleset_confirm|escape:'javascript'|escape}');">
                        <input type="hidden" name="token" value="{$token}">
                        <input type="hidden" name="op" value="ruleset">
                        <input type="hidden" name="state_hash" value="{$firewall.hash|escape}">
                        <label for="pmx-ruleset">{$pmx.lang.firewall_ruleset|escape}</label>
                        <select id="pmx-ruleset" name="ruleset" class="form-control input-sm">
                            {foreach from=$firewall.rulesets item=ruleset}
                                <option value="{$ruleset.id|escape}" title="{$ruleset.description|escape}">{$ruleset.name|escape}</option>
                            {/foreach}
                        </select>
                        <select name="mode" class="form-control input-sm">
                            <option value="replace">{$pmx.lang.firewall_ruleset_replace|escape}</option>
                            <option value="append">{$pmx.lang.firewall_ruleset_append|escape}</option>
                        </select>
                        <button type="submit"{$pmxPaused} class="btn btn-default btn-sm">{$pmx.lang.firewall_ruleset_apply|escape}</button>
                    </form>
                {/if}

                {if $firewall.appRules}
                    <p class="text-muted">
                        {$pmx.lang.firewall_apps|escape}
                        {foreach from=$firewall.appRules item=appRule}
                            <code>{$appRule.port|escape}/{$appRule.protocol|escape}</code> ({$appRule.app|escape})
                        {/foreach}
                    </p>
                {/if}
            {/if}

            {if $pmx.snapshots}
                {* Snapshots of the disk and settings (docs/adr/0051). *}
                <hr>
                <h4>{$pmx.lang.snapshots|escape} <small>{$pmx.snapshots.count|escape}</small></h4>
                <p class="text-muted">{$pmx.lang.snapshots_intro|escape}</p>
                {if $pmx.snapshots.unavailable}
                    <p class="text-muted">{$pmx.snapshots.unavailable|escape}</p>
                {/if}
                <table class="table table-condensed">
                    <tbody>
                        {foreach from=$pmx.snapshots.items item=snapshot}
                            <tr>
                                <td>{$snapshot.label|escape}</td>
                                <td class="text-muted">{$snapshot.time|escape}</td>
                                <td class="text-right">
                                    <form method="post" action="{$pmxAction}Snapshots" style="display: inline;" onsubmit="return confirm('{$pmx.lang.snapshot_rollback_confirm|escape:'javascript'|escape}');">
                                        <input type="hidden" name="token" value="{$token}">
                                        <input type="hidden" name="op" value="rollback">
                                        <input type="hidden" name="snapshot" value="{$snapshot.id|escape}">
                                        <button type="submit"{$pmxPaused} class="btn btn-warning btn-xs">{$pmx.lang.snapshot_rollback|escape}</button>
                                    </form>
                                    <form method="post" action="{$pmxAction}Snapshots" style="display: inline;" onsubmit="return confirm('{$pmx.lang.snapshot_delete_confirm|escape:'javascript'|escape}');">
                                        <input type="hidden" name="token" value="{$token}">
                                        <input type="hidden" name="op" value="delete">
                                        <input type="hidden" name="snapshot" value="{$snapshot.id|escape}">
                                        <button type="submit"{$pmxPaused} class="btn btn-danger btn-xs">{$pmx.lang.snapshot_delete|escape}</button>
                                    </form>
                                </td>
                            </tr>
                        {foreachelse}
                            <tr><td colspan="3" class="text-muted">{$pmx.lang.snapshots_none|escape}</td></tr>
                        {/foreach}
                    </tbody>
                </table>
                {if $pmx.snapshots.canTake}
                    <form method="post" action="{$pmxAction}Snapshots" class="form-inline" style="margin-bottom: 10px;">
                        <input type="hidden" name="token" value="{$token}">
                        <input type="hidden" name="op" value="take">
                        <input type="text" name="label" class="form-control input-sm" maxlength="64" placeholder="{$pmx.lang.snapshot_label|escape}">
                        <button type="submit"{$pmxPaused} class="btn btn-default btn-sm">{$pmx.lang.snapshot_take|escape}</button>
                    </form>
                {/if}
            {/if}

            {if $pmx.backups}
                {* Full copies of the server on backup storage (docs/adr/0051 §4). *}
                <hr>
                <h4>{$pmx.lang.backups|escape} <small>{$pmx.backups.count|escape}</small></h4>
                <p class="text-muted">{$pmx.lang.backups_intro|escape}</p>
                {if $pmx.backups.schedule}
                    <p>{$pmx.backups.schedule|escape}{if $pmx.backups.next} <span class="text-muted">{$pmx.backups.next|escape}</span>{/if}</p>
                {/if}
                {if $pmx.backups.unavailable}
                    <p class="text-muted">{$pmx.backups.unavailable|escape}</p>
                {/if}
                <table class="table table-condensed">
                    <tbody>
                        {foreach from=$pmx.backups.items item=backup}
                            <tr>
                                <td>
                                    {$backup.label|escape}
                                    {if $backup.reason}<br><small class="text-warning">{$backup.reason|escape}</small>{/if}
                                    {foreach from=$backup.exports item=export}
                                        <div class="small">
                                            <span class="{if $export.failed}text-danger{else}text-muted{/if}">{$export.target|escape}: {$export.status|escape}{if $export.expires} {$export.expires|escape}{/if}</span>
                                            {if $export.ready}
                                                <form method="post" action="{$pmxAction}DownloadBackup" style="display: inline;">
                                                    <input type="hidden" name="token" value="{$token}">
                                                    <input type="hidden" name="backup" value="{$backup.id|escape}">
                                                    <input type="hidden" name="export" value="{$export.id|escape}">
                                                    <button type="submit"{$pmxPaused} class="btn btn-link btn-xs">{$pmx.lang.backup_download|escape}</button>
                                                </form>
                                            {/if}
                                        </div>
                                    {/foreach}
                                    {if $backup.exportTargets}
                                        <form method="post" action="{$pmxAction}Backups" class="form-inline" style="margin-top: 4px;">
                                            <input type="hidden" name="token" value="{$token}">
                                            <input type="hidden" name="op" value="export">
                                            <input type="hidden" name="backup" value="{$backup.id|escape}">
                                            <select name="target" class="form-control input-sm" aria-label="{$pmx.lang.backup_export_target|escape}">
                                                {foreach from=$backup.exportTargets item=target}
                                                    <option value="{$target.id|escape}">{$target.name|escape}</option>
                                                {/foreach}
                                            </select>
                                            <button type="submit"{$pmxPaused} class="btn btn-default btn-xs">{$pmx.lang.backup_export|escape}</button>
                                        </form>
                                    {/if}
                                </td>
                                <td class="text-muted">{$backup.time|escape}</td>
                                <td class="text-muted">{$backup.size|escape}</td>
                                <td class="text-muted">{$backup.system|escape}</td>
                                <td class="text-right">
                                    {if $backup.downloadable}
                                        <form method="post" action="{$pmxAction}DownloadBackup" style="display: inline;">
                                            <input type="hidden" name="token" value="{$token}">
                                            <input type="hidden" name="backup" value="{$backup.id|escape}">
                                            <button type="submit"{$pmxPaused} class="btn btn-default btn-xs">{$pmx.lang.backup_download|escape}</button>
                                        </form>
                                    {/if}
                                    {if $backup.restorable}
                                        <form method="post" action="{$pmxAction}Backups" style="display: inline;" onsubmit="return confirm('{$pmx.lang.backup_restore_confirm|escape:'javascript'|escape}');">
                                            <input type="hidden" name="token" value="{$token}">
                                            <input type="hidden" name="op" value="restore">
                                            <input type="hidden" name="backup" value="{$backup.id|escape}">
                                            <button type="submit"{$pmxPaused} class="btn btn-warning btn-xs">{$pmx.lang.backup_restore|escape}</button>
                                        </form>
                                    {/if}
                                    <form method="post" action="{$pmxAction}Backups" style="display: inline;" onsubmit="return confirm('{$pmx.lang.backup_delete_confirm|escape:'javascript'|escape}');">
                                        <input type="hidden" name="token" value="{$token}">
                                        <input type="hidden" name="op" value="delete">
                                        <input type="hidden" name="backup" value="{$backup.id|escape}">
                                        <button type="submit"{$pmxPaused} class="btn btn-danger btn-xs">{$pmx.lang.snapshot_delete|escape}</button>
                                    </form>
                                </td>
                            </tr>
                        {foreachelse}
                            <tr><td colspan="5" class="text-muted">{$pmx.lang.backups_none|escape}</td></tr>
                        {/foreach}
                    </tbody>
                </table>
                {if $pmx.backups.canTake}
                    {if $pmx.backups.replaces}
                        <p class="text-warning">{$pmx.backups.replaces.warning|escape}</p>
                    {/if}
                    <form method="post" action="{$pmxAction}Backups" class="form-inline" style="margin-bottom: 10px;"{if $pmx.backups.replaces} onsubmit="return confirm('{$pmx.backups.replaces.confirm|escape:'javascript'|escape}');"{/if}>
                        <input type="hidden" name="token" value="{$token}">
                        <input type="hidden" name="op" value="take">
                        {if $pmx.backups.replaces}<input type="hidden" name="replaces" value="{$pmx.backups.replaces.id|escape}">{/if}
                        <input type="text" name="label" class="form-control input-sm" maxlength="64" placeholder="{$pmx.lang.snapshot_label|escape}">
                        <button type="submit"{$pmxPaused} class="btn btn-default btn-sm">{$pmx.lang.backup_take|escape}</button>
                    </form>
                {/if}
            {/if}

            {if $pmx.sshKeys}
                <hr>
                <h4>{$pmx.lang.ssh_keys|escape}</h4>
                <p class="text-muted">{$pmx.lang.ssh_keys_intro|escape}</p>
                <table class="table table-condensed">
                    <tbody>
                        {foreach from=$pmx.sshKeys.keys item=sshKey}
                            <tr>
                                <td>{if $sshKey.comment}{$sshKey.comment|escape}{else}<span class="text-muted">{$pmx.lang.ssh_key_no_comment|escape}</span>{/if}</td>
                                <td><code>{$sshKey.type|escape}</code> <code>{$sshKey.fingerprint|escape}</code></td>
                                <td class="text-right">
                                    <form method="post" action="{$pmxAction}SshKeys" style="display: inline;" onsubmit="return confirm('{$pmx.lang.ssh_key_delete_confirm|escape:'javascript'|escape}');">
                                        <input type="hidden" name="token" value="{$token}">
                                        <input type="hidden" name="op" value="delete">
                                        <input type="hidden" name="state_hash" value="{$pmx.sshKeys.hash|escape}">
                                        <input type="hidden" name="fingerprint" value="{$sshKey.fingerprint|escape}">
                                        <button type="submit"{$pmxPaused} class="btn btn-danger btn-xs">{$pmx.lang.ssh_key_delete|escape}</button>
                                    </form>
                                </td>
                            </tr>
                        {foreachelse}
                            <tr><td colspan="3" class="text-muted">{$pmx.lang.ssh_keys_none|escape}</td></tr>
                        {/foreach}
                    </tbody>
                </table>
                {if !$pmx.sshKeys.full}
                    <form method="post" action="{$pmxAction}SshKeys" style="margin-bottom: 10px;">
                        <input type="hidden" name="token" value="{$token}">
                        <input type="hidden" name="op" value="add">
                        <input type="hidden" name="state_hash" value="{$pmx.sshKeys.hash|escape}">
                        <div class="form-group">
                            <label for="pmx-ssh-key">{$pmx.lang.ssh_key_add_label|escape}</label>
                            <textarea id="pmx-ssh-key" name="public_key" class="form-control" rows="3" required placeholder="ssh-ed25519 AAAA... user@host" style="font-family: monospace;"></textarea>
                        </div>
                        <button type="submit"{$pmxPaused} class="btn btn-default btn-sm">{$pmx.lang.ssh_key_add|escape}</button>
                    </form>
                {/if}
            {/if}

            {if $pmx.osTemplates}
                <hr>
                <h4>{$pmx.lang.reinstall_title|escape}</h4>
                {if $pmx.server.reinstalls}
                    <p class="{if $pmx.server.reinstalls.allowed}help-block{else}text-warning{/if}">{$pmx.server.reinstalls.message|escape}</p>
                {/if}
                {if !$pmx.server.reinstalls || $pmx.server.reinstalls.allowed}
                <p class="text-danger">{$pmx.lang.reinstall_warning|escape}</p>
                <form method="post" action="{$pmxAction}Reinstall">
                    <input type="hidden" name="token" value="{$token}">
                    <div class="form-group">
                        <label for="pmx-os">{$pmx.lang.reinstall_os|escape}</label>
                        <select id="pmx-os" name="os_template" class="form-control">
                            {foreach from=$pmx.osTemplates item=template}
                                <option value="{$template.id|escape}">{$template.name|escape}</option>
                            {/foreach}
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="pmx-reinstall-ssh-key">{$pmx.lang.reinstall_ssh_key|escape}</label>
                        <textarea id="pmx-reinstall-ssh-key" name="ssh_key" rows="2" class="form-control" placeholder="ssh-ed25519 AAAA…"></textarea>
                    </div>
                    {if $pmx.reinstallApps}
                        <div class="form-group">
                            <label for="pmx-reinstall-app">{$pmx.lang.reinstall_app|escape}</label>
                            <select id="pmx-reinstall-app" name="app" class="form-control">
                                <option value="">{$pmx.lang.reinstall_no_app|escape}</option>
                                {foreach from=$pmx.reinstallApps item=app}
                                    <option value="{$app.id|escape}">{$app.name|escape}</option>
                                {/foreach}
                            </select>
                            <p class="help-block">{$pmx.lang.reinstall_app_hint|escape}</p>
                        </div>
                    {/if}
                    <div class="checkbox">
                        <label><input type="checkbox" name="confirm" value="1" required> {$pmx.lang.reinstall_confirm|escape}</label>
                    </div>
                    <button type="submit"{$pmxPaused} class="btn btn-danger">{$pmx.lang.reinstall_submit|escape}</button>
                </form>
                {/if}
            {/if}

            {if $pmx.installations || $pmx.apps}
                <hr>
                <h4>{$pmx.lang.apps|escape}</h4>
            {/if}

            {if $pmx.installations}
                <table class="table table-condensed">
                    <tbody>
                        {foreach from=$pmx.installations item=installation}
                            <tr>
                                <td><strong>{$installation.name|escape}</strong></td>
                                <td>
                                    <span class="label {if $installation.status == 'installed'}label-success{elseif $installation.danger}label-danger{elseif $installation.busy}label-warning{else}label-default{/if}">{$installation.statusLabel|escape}</span>
                                    {if $installation.busy} {$installation.progress|escape}%{/if}
                                    {if $installation.error}<div class="text-danger small">{$installation.error|escape}</div>{/if}
                                </td>
                                <td>
                                    {pmx_app_outputs outputs=$installation.outputs installationId=$installation.id wrapDiv=true}
                                    {if $installation.canCancel}
                                        <form method="post" action="{$pmxAction}CancelApp" class="form-inline" onsubmit="return confirm('{$pmx.lang.app_cancel_confirm|escape:'javascript'|escape}');">
                                            <input type="hidden" name="token" value="{$token}">
                                            <input type="hidden" name="installation" value="{$installation.id|escape}">
                                            <button type="submit" class="btn btn-default btn-sm">{$pmx.lang.app_cancel|escape}</button>
                                        </form>
                                    {/if}
                                    {if $installation.failed}
                                        <form method="post" action="{$pmxAction}RetryApp" class="form-inline">
                                            <input type="hidden" name="token" value="{$token}">
                                            <input type="hidden" name="installation" value="{$installation.id|escape}">
                                            <button type="submit"{$pmxPaused} class="btn btn-default btn-sm">{$pmx.lang.app_retry|escape}</button>
                                        </form>
                                    {/if}
                                    {if !$installation.runBusy}
                                        {foreach from=$installation.actions item=appAction}
                                            <form method="post" action="{$pmxAction}RunAppAction" class="well well-sm" style="margin-top: 8px">
                                                <input type="hidden" name="token" value="{$token}">
                                                <input type="hidden" name="installation" value="{$installation.id|escape}">
                                                <input type="hidden" name="app_action" value="{$appAction.key|escape}">
                                                <strong>{$appAction.label|escape}</strong>
                                                {pmx_app_inputs inputs=$appAction.inputs prefix="pmx-action-{$installation.id}-{$appAction.key}"}
                                                <button type="submit"{$pmxPaused} class="btn btn-default btn-sm">{$pmx.lang.app_run_submit|escape}</button>
                                            </form>
                                        {/foreach}
                                        {if $installation.upgrade}
                                            <form method="post" action="{$pmxAction}UpgradeApp" class="well well-sm" style="margin-top: 8px" onsubmit="return confirm('{$pmx.lang.app_upgrade_confirm|escape:'javascript'|escape}');">
                                                <input type="hidden" name="token" value="{$token}">
                                                <input type="hidden" name="installation" value="{$installation.id|escape}">
                                                {pmx_app_inputs inputs=$installation.upgrade.inputs prefix="pmx-upgrade-{$installation.id}"}
                                                <button type="submit"{$pmxPaused} class="btn btn-primary btn-sm">{$installation.upgrade.label|escape}</button>
                                            </form>
                                        {/if}
                                        {if $installation.canUninstall}
                                            <form method="post" action="{$pmxAction}UninstallApp" class="form-inline" onsubmit="return confirm('{$pmx.lang.app_uninstall_confirm|escape:'javascript'|escape}');">
                                                <input type="hidden" name="token" value="{$token}">
                                                <input type="hidden" name="installation" value="{$installation.id|escape}">
                                                <button type="submit"{$pmxPaused} class="btn btn-danger btn-sm">{$pmx.lang.app_uninstall|escape}</button>
                                            </form>
                                        {/if}
                                    {else}
                                        <p class="text-muted small">{$pmx.lang.app_run_busy|escape}</p>
                                    {/if}
                                    {if $installation.runs}
                                        <div class="small" style="margin-top: 8px">
                                            <span class="text-muted">{$pmx.lang.app_runs|escape}</span>
                                            {foreach from=$installation.runs item=run}
                                                <div>
                                                    {$run.label|escape}:
                                                    <span class="label {if $run.status == 'succeeded'}label-success{elseif $run.failed}label-danger{elseif $run.busy}label-warning{else}label-default{/if}">{$run.statusLabel|escape}</span>
                                                    {if $run.error}<span class="text-danger">{$run.error|escape}</span>{/if}
                                                    {if $run.canCancel}
                                                        <form method="post" action="{$pmxAction}CancelApp" style="display: inline" onsubmit="return confirm('{$pmx.lang.app_cancel_confirm|escape:'javascript'|escape}');">
                                                            <input type="hidden" name="token" value="{$token}">
                                                            <input type="hidden" name="installation" value="{$installation.id|escape}">
                                                            <input type="hidden" name="run" value="{$run.id|escape}">
                                                            <button type="submit" class="btn btn-link btn-xs">{$pmx.lang.app_cancel|escape}</button>
                                                        </form>
                                                    {/if}
                                                    {pmx_app_outputs outputs=$run.outputs installationId=$installation.id runId=$run.id}
                                                </div>
                                            {/foreach}
                                        </div>
                                    {/if}
                                </td>
                            </tr>
                        {/foreach}
                    </tbody>
                </table>
            {/if}

            {if $pmx.appsBusy}
                <p class="text-muted">{$pmx.lang.app_busy|escape}</p>
            {elseif $pmx.apps}
                <h5>{$pmx.lang.app_install|escape}</h5>
                <p class="text-muted">{$pmx.lang.app_install_hint|escape}</p>
                {foreach from=$pmx.apps item=app}
                    {if $app.buy}
                        <div class="well well-sm">
                            <p><strong>{$app.name|escape}</strong> <span class="text-muted">{$app.description|escape}</span></p>
                            <p class="text-muted">{$pmx.lang.app_buy_hint|escape}</p>
                            <a href="{$pmx.addonsUrl|escape}" class="btn btn-default btn-sm">{$pmx.lang.app_buy|escape}</a>
                        </div>
                    {else}
                    <form method="post" action="{$pmxAction}InstallApp" class="well well-sm">
                        {if $app.licence_required}
                            <p class="text-warning">{$pmx.lang.app_licence_required|escape}</p>
                        {/if}
                        <input type="hidden" name="token" value="{$token}">
                        <input type="hidden" name="app" value="{$app.id|escape}">
                        <p><strong>{$app.name|escape}</strong> <span class="text-muted">{$app.description|escape}</span></p>
                        {pmx_app_inputs inputs=$app.inputs prefix="pmx-app-{$app.id}"}
                        <button type="submit"{$pmxPaused} class="btn btn-primary btn-sm">{$pmx.lang.app_install_submit|escape}</button>
                    </form>
                    {/if}
                {/foreach}
            {/if}
        {/if}
    {/if}
</div>
