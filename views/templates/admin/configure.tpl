{**
 * LMN MCP connector
 *
 * @author    Roman Pospíšilík
 * @license   PolyForm-Shield-1.0.0 https://polyformproject.org/licenses/shield/1.0.0
 *}
<style>
  .lmn-mcp pre { white-space: pre-wrap; word-break: break-all; background: #f5f6f7; border: 1px solid #dfe3e6; padding: 10px; font-size: 12px; }
  .lmn-mcp .lmn-status { font-size: 16px; margin-bottom: 12px; }
  .lmn-mcp .lmn-dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 6px; vertical-align: middle; }
  .lmn-mcp .lmn-on { background: #2e9e4f; }
  .lmn-mcp .lmn-off { background: #999; }
  .lmn-mcp .lmn-token { font-family: monospace; font-size: 14px; background: #fff8e1; border: 1px solid #f0c36d; padding: 8px; word-break: break-all; }
  .lmn-mcp table.lmn-log td { font-size: 12px; vertical-align: top; }
  .lmn-mcp table.lmn-log td.lmn-args { max-width: 420px; word-break: break-all; font-family: monospace; }
  .lmn-mcp .lmn-actions form { display: inline-block; margin-right: 6px; }
  .lmn-mcp .lmn-item { border: 1px solid #dfe3e6; border-radius: 4px; padding: 10px 12px; margin-bottom: 12px; }
  .lmn-mcp .lmn-item.lmn-pending { border-color: #f0c36d; background: #fffdf5; }
  .lmn-mcp .lmn-item h4 { margin: 0 0 6px; }
  .lmn-mcp .lmn-sql { white-space: pre-wrap; word-break: break-word; font-family: monospace; font-size: 12px; background: #f5f6f7; border: 1px solid #dfe3e6; padding: 8px; margin: 6px 0; }
  .lmn-mcp table.lmn-preview { font-size: 11px; margin: 6px 0; }
  .lmn-mcp table.lmn-preview td, .lmn-mcp table.lmn-preview th { padding: 2px 6px; border: 1px solid #e5e7e9; max-width: 260px; word-break: break-word; vertical-align: top; }
  .lmn-mcp table.lmn-preview td.lmn-changed { background: #fff3cd; }
  .lmn-mcp .lmn-diff { font-family: monospace; font-size: 12px; border: 1px solid #dfe3e6; margin: 4px 0 10px; overflow-x: auto; }
  .lmn-mcp .lmn-diff div { white-space: pre; padding: 0 6px; }
  .lmn-mcp .lmn-diff .lmn-add { background: #e6ffed; }
  .lmn-mcp .lmn-diff .lmn-del { background: #ffeef0; }
  .lmn-mcp .lmn-diff .lmn-hunk { background: #f1f8ff; color: #57606a; }
  .lmn-mcp details summary { cursor: pointer; }
  .lmn-mcp .lmn-files { font-family: monospace; font-size: 12px; max-height: 160px; overflow: auto; }
</style>

<div class="lmn-mcp">

  {* -------------------------------------------------------------- status *}
  <div class="panel">
    <div class="panel-heading"><i class="icon-plug"></i> {l s='Connection' mod='lmn_mcp'}</div>

    <div class="lmn-status">
      {if $lmn.active}
        <span class="lmn-dot lmn-on"></span>
        <strong>{l s='Active' mod='lmn_mcp'}</strong>
        &mdash; {l s='expires at' mod='lmn_mcp'} {$lmn.expires_at|escape:'htmlall':'UTF-8'}
        (<span id="lmn-remaining" data-seconds="{$lmn.remaining|intval}"></span>)
      {else}
        <span class="lmn-dot lmn-off"></span>
        <strong>{l s='Inactive' mod='lmn_mcp'}</strong> &mdash; {l s='the endpoint refuses all requests.' mod='lmn_mcp'}
      {/if}
    </div>
    <p>
      {if $lmn.has_token}
        {l s='Token ending with' mod='lmn_mcp'} <code>…{$lmn.token_hint|escape:'htmlall':'UTF-8'}</code>
        {if $lmn.token_created}({l s='created' mod='lmn_mcp'} {$lmn.token_created|escape:'htmlall':'UTF-8'}){/if}
        &mdash; {l s='stays the same after deactivation and the next activation.' mod='lmn_mcp'}
      {else}
        {l s='No token yet; it is created at the first activation.' mod='lmn_mcp'}
      {/if}
    </p>

    <div class="lmn-actions">
      {if !$lmn.active}
        <form method="post" action="{$lmn.form_action|escape:'htmlall':'UTF-8'}">
          <button type="submit" name="submitLmnMcpActivate" class="btn btn-primary">
            <i class="icon-play"></i> {l s='Activate' mod='lmn_mcp'} ({$lmn.settings.LMN_MCP_DURATION|intval} min)
          </button>
        </form>
      {/if}
      {if $lmn.active}
        <form method="post" action="{$lmn.form_action|escape:'htmlall':'UTF-8'}">
          <button type="submit" name="submitLmnMcpExtend" class="btn btn-default">
            <i class="icon-time"></i> {l s='Extend by' mod='lmn_mcp'} {$lmn.settings.LMN_MCP_DURATION|intval} min
          </button>
        </form>
        <form method="post" action="{$lmn.form_action|escape:'htmlall':'UTF-8'}">
          <button type="submit" name="submitLmnMcpDeactivate" class="btn btn-danger">
            <i class="icon-stop"></i> {l s='Deactivate now' mod='lmn_mcp'}
          </button>
        </form>
      {/if}
      {if $lmn.has_token}
        <form method="post" action="{$lmn.form_action|escape:'htmlall':'UTF-8'}">
          <button type="submit" name="submitLmnMcpNewToken" class="btn btn-default"
            onclick="return confirm('{l s='The current token stops working and every client must be reconnected with the new one. Continue?' mod='lmn_mcp' js=1}');">
            <i class="icon-key"></i> {l s='Generate new token' mod='lmn_mcp'}
          </button>
        </form>
      {/if}
    </div>

    {if $lmn.new_token}
      <hr>
      <p><strong>{l s='Token (shown only once):' mod='lmn_mcp'}</strong></p>
      <div class="lmn-token" id="lmn-token">{$lmn.new_token|escape:'htmlall':'UTF-8'}</div>
      <p class="help-block">{l s='Only a hash is stored in the shop. If you lose the token, generate a new one.' mod='lmn_mcp'}</p>
      {if $lmn.settings.LMN_MCP_URL_TOKEN}
        <p><strong>{l s='URL for a claude.ai custom connector (shown only once):' mod='lmn_mcp'}</strong></p>
        <div class="lmn-token">{$lmn.connector_url|escape:'htmlall':'UTF-8'}</div>
      {/if}
    {/if}

    {if !$lmn.is_https && $lmn.settings.LMN_MCP_REQUIRE_HTTPS}
      <div class="alert alert-warning">{l s='The shop URL is not HTTPS, but HTTPS is required in the settings. Requests will be refused.' mod='lmn_mcp'}</div>
    {/if}
    {if isset($lmn.db_status.error)}
      <div class="alert alert-danger">{l s='Database safety check failed:' mod='lmn_mcp'} {$lmn.db_status.error|escape:'htmlall':'UTF-8'}</div>
    {/if}

    <hr>
    <h4>{l s='Connect Claude Code' mod='lmn_mcp'}</h4>
    <p>{l s='Endpoint:' mod='lmn_mcp'} <code>{$lmn.endpoint|escape:'htmlall':'UTF-8'}</code></p>
    <p>{l s='A) One command (stores the token in your local Claude Code config):' mod='lmn_mcp'}</p>
    <pre>{$lmn.cli_command|escape:'htmlall':'UTF-8'}</pre>
    <p>{l s='B) Project file .mcp.json; the token is read from the LMN_MCP_TOKEN environment variable, so the file can be committed:' mod='lmn_mcp'}</p>
    <pre>{$lmn.mcp_json|escape:'htmlall':'UTF-8'}</pre>
    <p>{l s='C) Claude on the web (Settings > Connectors > Add custom connector), which cannot send headers: the token goes into the URL.' mod='lmn_mcp'}</p>
    {if $lmn.settings.LMN_MCP_URL_TOKEN}
      <pre>{$lmn.connector_url|escape:'htmlall':'UTF-8'}</pre>
    {else}
      <div class="alert alert-info">{l s='Token in the URL is disabled. Enable it in the settings below.' mod='lmn_mcp'}</div>
    {/if}
    <p class="help-block">{l s='The token does not change on activation or deactivation, so the client stays configured. Only after you generate a new token must it be updated in the client. Outside the session window the client simply gets no answers.' mod='lmn_mcp'}</p>
  </div>

  {* ----------------------------------------------------- proposed changes *}
  {if $lmn.settings.LMN_MCP_ALLOW_WRITES || $lmn.changes}
  <div class="panel" id="lmn-changes">
    <div class="panel-heading"><i class="icon-pencil"></i> {l s='Proposed data changes' mod='lmn_mcp'}</div>
    {if !$lmn.settings.LMN_MCP_ALLOW_WRITES}
      <div class="alert alert-info">{l s='Proposals are disabled in the settings; the assistant cannot create new ones.' mod='lmn_mcp'}</div>
    {/if}
    {if $lmn.changes}
      {foreach $lmn.changes as $c}
        <div class="lmn-item{if $c.status == 'pending'} lmn-pending{/if}">
          <h4>
            #{$c.id_lmn_mcp_change|intval} &nbsp;
            <span class="label {if $c.status == 'pending'}label-warning{elseif $c.status == 'executed'}label-success{elseif $c.status == 'failed'}label-danger{else}label-default{/if}">{$c.status|escape:'htmlall':'UTF-8'}</span>
            &nbsp; {$c.stmt_type|escape:'htmlall':'UTF-8'} <code>{$c.table_name|escape:'htmlall':'UTF-8'}</code>
            &nbsp; <small>{$c.date_add|escape:'htmlall':'UTF-8'}</small>
          </h4>
          <p><strong>{$c.description|escape:'htmlall':'UTF-8'}</strong></p>
          <div class="lmn-sql">{$c.sql_text|escape:'htmlall':'UTF-8'}</div>
          <p>
            {if $c.status == 'pending'}{l s='Dry run:' mod='lmn_mcp'}{/if}
            {l s='matched rows' mod='lmn_mcp'} <strong>{$c.matched_rows|intval}</strong>,
            {l s='changed rows' mod='lmn_mcp'} <strong>{$c.affected_rows|intval}</strong>.
            {if $c.undo_available}<span class="label label-success">{l s='can be undone' mod='lmn_mcp'}</span>{else}<span class="label label-danger">{l s='cannot be undone' mod='lmn_mcp'}</span> <small>{$c.undo_note|escape:'htmlall':'UTF-8'}</small>{/if}
          </p>
          {foreach $c.warnings as $w}<div class="alert alert-warning" style="margin:4px 0;padding:6px 10px;">{$w|escape:'htmlall':'UTF-8'}</div>{/foreach}
          {if $c.message}<p class="help-block">{$c.message|escape:'htmlall':'UTF-8'}</p>{/if}
          {if $c.status == 'pending' && $c.preview && $c.preview.columns}
            <details>
              <summary>{l s='Preview of the first rows (before / after)' mod='lmn_mcp'}</summary>
              <div style="overflow-x:auto">
              <table class="lmn-preview">
                <tr><th></th>{foreach $c.preview.columns as $col}<th>{$col|escape:'htmlall':'UTF-8'}</th>{/foreach}</tr>
                {foreach $c.preview.before as $i => $row}
                  <tr><th>{l s='before' mod='lmn_mcp'}</th>{foreach $row as $v}<td>{if $v === null}<em>NULL</em>{else}{$v|escape:'htmlall':'UTF-8'}{/if}</td>{/foreach}</tr>
                  {if isset($c.preview.after[$i])}
                    <tr><th>{l s='after' mod='lmn_mcp'}</th>{foreach $c.preview.after[$i] as $j => $v}<td{if $row[$j] !== $v} class="lmn-changed"{/if}>{if $v === null}<em>NULL</em>{else}{$v|escape:'htmlall':'UTF-8'}{/if}</td>{/foreach}</tr>
                  {/if}
                {/foreach}
                {if !$c.preview.before}
                  {foreach $c.preview.after as $row}
                    <tr><th>{l s='new' mod='lmn_mcp'}</th>{foreach $row as $v}<td class="lmn-changed">{if $v === null}<em>NULL</em>{else}{$v|escape:'htmlall':'UTF-8'}{/if}</td>{/foreach}</tr>
                  {/foreach}
                {/if}
              </table>
              </div>
            </details>
          {/if}
          {if $c.status == 'pending' || ($c.status == 'executed' && $c.undo_available)}
            <form method="post" action="{$lmn.form_action|escape:'htmlall':'UTF-8'}#lmn-changes" class="lmn-actions" style="margin-top:8px">
              <input type="hidden" name="id_change" value="{$c.id_lmn_mcp_change|intval}">
              <input type="hidden" name="submitLmnMcpChange" value="1">
              {if $c.status == 'pending'}
                <button type="submit" name="change_action" value="execute" class="btn btn-primary"
                  onclick="return confirm('{l s='Execute this change on the live database?' mod='lmn_mcp' js=1}');">
                  <i class="icon-check"></i> {l s='Approve and execute' mod='lmn_mcp'}
                </button>
                <button type="submit" name="change_action" value="dryrun" class="btn btn-default"><i class="icon-refresh"></i> {l s='Dry run again' mod='lmn_mcp'}</button>
                <button type="submit" name="change_action" value="reject" class="btn btn-default"><i class="icon-remove"></i> {l s='Reject' mod='lmn_mcp'}</button>
              {else}
                <button type="submit" name="change_action" value="undo" class="btn btn-warning"
                  onclick="return confirm('{l s='Restore the rows as they were before this change? Later edits of the same rows are overwritten.' mod='lmn_mcp' js=1}');">
                  <i class="icon-undo"></i> {l s='Undo' mod='lmn_mcp'}
                </button>
              {/if}
            </form>
          {/if}
        </div>
      {/foreach}
    {else}
      <p>{l s='No proposals yet.' mod='lmn_mcp'}</p>
    {/if}
  </div>
  {/if}

  {* ------------------------------------------------------ module uploads *}
  {if $lmn.settings.LMN_MCP_MODULE_INSTALL || $lmn.settings.LMN_MCP_MODULE_UPGRADE || $lmn.uploads}
  <div class="panel" id="lmn-uploads">
    <div class="panel-heading"><i class="icon-puzzle-piece"></i> {l s='Module uploads' mod='lmn_mcp'}</div>
    {if !$lmn.zip_available}
      <div class="alert alert-danger">{l s='The PHP zip extension is missing; module uploads do not work.' mod='lmn_mcp'}</div>
    {/if}
    {if $lmn.uploads}
      {foreach $lmn.uploads as $u}
        <div class="lmn-item{if $u.status == 'pending' || $u.status == 'files_replaced'} lmn-pending{/if}">
          <h4>
            #{$u.id_lmn_mcp_upload|intval} &nbsp;
            <span class="label {if $u.status == 'pending' || $u.status == 'files_replaced'}label-warning{elseif $u.status == 'applied'}label-success{elseif $u.status == 'failed' || $u.status == 'error'}label-danger{else}label-default{/if}">{$u.status|escape:'htmlall':'UTF-8'}</span>
            &nbsp; <code>{$u.module_name|escape:'htmlall':'UTF-8'}</code>
            {if $u.action == 'install'}{l s='install' mod='lmn_mcp'} {$u.version_new|escape:'htmlall':'UTF-8'}{else}{l s='upgrade' mod='lmn_mcp'} {$u.version_old|escape:'htmlall':'UTF-8'} &rarr; {$u.version_new|escape:'htmlall':'UTF-8'}{/if}
            &nbsp; <small>{$u.date_add|escape:'htmlall':'UTF-8'}, {($u.size/1024)|string_format:'%.0f'} kB</small>
          </h4>
          {if isset($u.summary.added)}
            <p>
              {l s='new files' mod='lmn_mcp'} <strong>{$u.n_added|intval}</strong>,
              {l s='changed' mod='lmn_mcp'} <strong>{$u.n_changed|intval}</strong>,
              {l s='unchanged' mod='lmn_mcp'} {$u.summary.unchanged|intval},
              {l s='only on the server (kept)' mod='lmn_mcp'} {$u.n_only_on_server|intval}
              &nbsp; <a href="{$lmn.form_action|escape:'htmlall':'UTF-8'}&amp;lmnMcpDiff={$u.id_lmn_mcp_upload|intval}#lmn-diff">{l s='Show diff' mod='lmn_mcp'}</a>
            </p>
            {if isset($u.summary.warnings)}{foreach $u.summary.warnings as $w}<div class="alert alert-warning" style="margin:4px 0;padding:6px 10px;">{$w|escape:'htmlall':'UTF-8'}</div>{/foreach}{/if}
          {/if}
          {if $u.message}<p class="help-block">{$u.message|escape:'htmlall':'UTF-8'}</p>{/if}
          {if $u.status == 'pending' || $u.status == 'applied' || $u.status == 'failed' || $u.status == 'files_replaced'}
            <form method="post" action="{$lmn.form_action|escape:'htmlall':'UTF-8'}#lmn-uploads" class="lmn-actions">
              <input type="hidden" name="id_upload" value="{$u.id_lmn_mcp_upload|intval}">
              <input type="hidden" name="submitLmnMcpUpload" value="1">
              {if $u.status == 'pending'}
                <button type="submit" name="upload_action" value="apply" class="btn btn-primary"
                  onclick="return confirm('{l s='Back up the current module files and install/upgrade this version?' mod='lmn_mcp' js=1}');">
                  <i class="icon-check"></i> {l s='Approve and install' mod='lmn_mcp'}
                </button>
                <button type="submit" name="upload_action" value="reject" class="btn btn-default"><i class="icon-remove"></i> {l s='Reject' mod='lmn_mcp'}</button>
              {else}
                {if $u.status == 'files_replaced'}
                  <a class="btn btn-primary" href="{$lmn.form_action|escape:'htmlall':'UTF-8'}&amp;lmnMcpFinishUpload={$u.id_lmn_mcp_upload|intval}#lmn-uploads"><i class="icon-play"></i> {l s='Finish installation' mod='lmn_mcp'}</a>
                {/if}
                <button type="submit" name="upload_action" value="rollback" class="btn btn-warning"
                  onclick="return confirm('{l s='Restore the module files from the backup? Database changes made by install/upgrade scripts are not reverted.' mod='lmn_mcp' js=1}');">
                  <i class="icon-undo"></i> {l s='Roll back' mod='lmn_mcp'}
                </button>
              {/if}
            </form>
          {/if}
        </div>
      {/foreach}
    {else}
      <p>{l s='No uploads yet.' mod='lmn_mcp'}</p>
    {/if}

    {if $lmn.diff_upload}
      <hr>
      <h4 id="lmn-diff">{l s='Diff of upload' mod='lmn_mcp'} #{$lmn.diff_upload.id_lmn_mcp_upload|intval} <code>{$lmn.diff_upload.module_name|escape:'htmlall':'UTF-8'}</code> <small>({l s='compared with the files on the server now' mod='lmn_mcp'})</small></h4>
      {foreach $lmn.diffs as $d}
        <details{if $d.status == 'changed'} open{/if}>
          <summary>
            <span class="label {if $d.status == 'added'}label-success{elseif $d.status == 'changed'}label-warning{else}label-default{/if}">{$d.status|escape:'htmlall':'UTF-8'}</span>
            <code>{$d.path|escape:'htmlall':'UTF-8'}</code>
            {if isset($d.diff)}<small>+{$d.diff.added|intval} -{$d.diff.removed|intval}</small>{/if}
            {if isset($d.note)}<small>{$d.note|escape:'htmlall':'UTF-8'}</small>{/if}
          </summary>
          {if isset($d.diff)}
            {if $d.diff.too_large}
              <p class="help-block">{l s='The files differ too much to show a diff.' mod='lmn_mcp'}</p>
            {else}
              <div class="lmn-diff">
                {foreach $d.diff.hunks as $h}
                  <div class="lmn-hunk">{$h.header|escape:'htmlall':'UTF-8'}</div>
                  {foreach $h.lines as $line}<div class="{if $line.type == '+'}lmn-add{elseif $line.type == '-'}lmn-del{/if}">{$line.type|escape:'htmlall':'UTF-8'}{$line.text|escape:'htmlall':'UTF-8'}</div>{/foreach}
                {/foreach}
              </div>
            {/if}
          {/if}
        </details>
      {foreachelse}
        <p>{l s='No differences.' mod='lmn_mcp'}</p>
      {/foreach}
    {/if}
    {if $lmn.storage_dir}<p class="help-block">{l s='Uploaded ZIPs and backups are stored in' mod='lmn_mcp'} <code>{$lmn.storage_dir|escape:'htmlall':'UTF-8'}</code></p>{/if}
  </div>
  {/if}

  {* -------------------------------------------------------------- dump *}
  <div class="panel" id="lmn-dump">
    <div class="panel-heading"><i class="icon-download"></i> {l s='Database dump for a local copy' mod='lmn_mcp'}</div>
    <form method="post" action="{$lmn.form_action|escape:'htmlall':'UTF-8'}" class="form-horizontal">
      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Profile' mod='lmn_mcp'}</label>
        <div class="col-lg-9">
          <select name="dump_profile" class="form-control" style="max-width:320px">
            <option value="structure">{l s='structure only' mod='lmn_mcp'}</option>
            <option value="catalog" selected>{l s='catalog (no customers, orders, carts)' mod='lmn_mcp'}</option>
            <option value="full">{l s='full (without logs and statistics)' mod='lmn_mcp'}</option>
          </select>
        </div>
      </div>
      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Options' mod='lmn_mcp'}</label>
        <div class="col-lg-9">
          <label class="checkbox-inline"><input type="checkbox" name="dump_anonymize" value="1" checked> {l s='Anonymise personal data and empty secrets' mod='lmn_mcp'}</label><br>
          <label class="checkbox-inline"><input type="checkbox" name="dump_disable_mail" value="1" checked> {l s='Turn e-mails off (with a local domain)' mod='lmn_mcp'}</label>
        </div>
      </div>
      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Local domain' mod='lmn_mcp'}</label>
        <div class="col-lg-3"><input type="text" name="dump_local_domain" class="form-control" placeholder="localhost:8080"></div>
        <div class="col-lg-6"><p class="help-block">{l s='Optional. Sets the shop domain in the dump and turns SSL off.' mod='lmn_mcp'}</p></div>
      </div>
      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Leave out data of' mod='lmn_mcp'}</label>
        <div class="col-lg-4"><input type="text" name="dump_exclude" class="form-control" placeholder="product_lang, stock_mvt*"></div>
        <div class="col-lg-5 form-inline">{l s='and tables over' mod='lmn_mcp'} <input type="number" min="0" name="dump_max_table_mb" value="0" class="form-control" style="width:80px"> MB <small>(0 = {l s='no limit' mod='lmn_mcp'})</small></div>
      </div>
      <div class="panel-footer">
        <button type="submit" name="submitLmnMcpDump" class="btn btn-default pull-right"><i class="process-icon-download"></i> {l s='Download dump' mod='lmn_mcp'}</button>
      </div>
    </form>
  </div>

  {* ------------------------------------------------------------ settings *}
  <div class="panel">
    <div class="panel-heading"><i class="icon-cogs"></i> {l s='Settings' mod='lmn_mcp'}</div>
    <form method="post" action="{$lmn.form_action|escape:'htmlall':'UTF-8'}" class="form-horizontal" autocomplete="off">

      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Session length (minutes)' mod='lmn_mcp'}</label>
        <div class="col-lg-2">
          <input type="number" min="1" max="{$lmn.max_duration|intval}" name="LMN_MCP_DURATION" value="{$lmn.settings.LMN_MCP_DURATION|intval}" class="form-control">
        </div>
        <div class="col-lg-7"><p class="help-block">{l s='Used for activation and for each extension. Maximum' mod='lmn_mcp'} {$lmn.max_duration|intval} min.</p></div>
      </div>

      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Allowed IP addresses' mod='lmn_mcp'}</label>
        <div class="col-lg-6">
          <input type="text" name="LMN_MCP_IP_WHITELIST" value="{$lmn.settings.LMN_MCP_IP_WHITELIST|escape:'htmlall':'UTF-8'}" class="form-control" placeholder="203.0.113.10, 192.168.0.0/24">
          <p class="help-block">{l s='Empty = any IP (token is still required). Your current IP:' mod='lmn_mcp'} <code>{$lmn.my_ip|escape:'htmlall':'UTF-8'}</code></p>
        </div>
      </div>

      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Require HTTPS' mod='lmn_mcp'}</label>
        <div class="col-lg-9">
          <label class="checkbox-inline"><input type="checkbox" name="LMN_MCP_REQUIRE_HTTPS" value="1" {if $lmn.settings.LMN_MCP_REQUIRE_HTTPS}checked{/if}> {l s='Refuse plain HTTP (disable only for a local Docker shop).' mod='lmn_mcp'}</label>
        </div>
      </div>

      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Token in URL' mod='lmn_mcp'}</label>
        <div class="col-lg-9">
          <label class="checkbox-inline"><input type="checkbox" name="LMN_MCP_URL_TOKEN" value="1" {if $lmn.settings.LMN_MCP_URL_TOKEN}checked{/if}> {l s='Also accept the token as ?token= in the endpoint URL (for Claude on the web).' mod='lmn_mcp'}</label>
          <p class="help-block">{l s='The URL with the token can end up in the web server access log. Restrict the allowed IP addresses: Claude on the web connects from' mod='lmn_mcp'} <code>{$lmn.anthropic_ips|escape:'htmlall':'UTF-8'}</code></p>
        </div>
      </div>

      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Masking' mod='lmn_mcp'}</label>
        <div class="col-lg-9">
          <label class="checkbox-inline"><input type="checkbox" name="LMN_MCP_MASK_PII" value="1" {if $lmn.settings.LMN_MCP_MASK_PII}checked{/if}> {l s='Personal data (columns below + any e-mail address)' mod='lmn_mcp'}</label><br>
          <label class="checkbox-inline"><input type="checkbox" name="LMN_MCP_MASK_SECRETS" value="1" {if $lmn.settings.LMN_MCP_MASK_SECRETS}checked{/if}> {l s='Secrets in configuration (keys, passwords, tokens)' mod='lmn_mcp'}</label>
        </div>
      </div>

      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Masked columns' mod='lmn_mcp'}</label>
        <div class="col-lg-9">
          <textarea name="LMN_MCP_MASK_COLUMNS" rows="3" class="form-control">{$lmn.settings.LMN_MCP_MASK_COLUMNS|escape:'htmlall':'UTF-8'}</textarea>
          <p class="help-block">{l s='Comma separated column names, * wildcard allowed (e.g. *_email). Limit a name to one table with table.column, table without prefix (e.g. customer_message.message).' mod='lmn_mcp'}</p>
        </div>
      </div>

      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Limits' mod='lmn_mcp'}</label>
        <div class="col-lg-9 form-inline">
          {l s='max rows' mod='lmn_mcp'} <input type="number" min="1" max="10000" name="LMN_MCP_MAX_ROWS" value="{$lmn.settings.LMN_MCP_MAX_ROWS|intval}" class="form-control" style="width:100px">
          &nbsp; {l s='query timeout (s)' mod='lmn_mcp'} <input type="number" min="1" max="300" name="LMN_MCP_QUERY_TIMEOUT" value="{$lmn.settings.LMN_MCP_QUERY_TIMEOUT|intval}" class="form-control" style="width:80px">
          &nbsp; {l s='requests per minute' mod='lmn_mcp'} <input type="number" min="0" max="10000" name="LMN_MCP_RATE_LIMIT" value="{$lmn.settings.LMN_MCP_RATE_LIMIT|intval}" class="form-control" style="width:90px">
        </div>
      </div>

      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Read-only database user' mod='lmn_mcp'}</label>
        <div class="col-lg-9 form-inline">
          <input type="text" name="LMN_MCP_RO_USER" value="{$lmn.settings.LMN_MCP_RO_USER|escape:'htmlall':'UTF-8'}" class="form-control" placeholder="{l s='user' mod='lmn_mcp'}" autocomplete="off">
          <input type="password" name="LMN_MCP_RO_PASS" value="" class="form-control" placeholder="{if $lmn.settings.has_ro_pass}{l s='(unchanged)' mod='lmn_mcp'}{else}{l s='password' mod='lmn_mcp'}{/if}" autocomplete="new-password">
          <p class="help-block">
            {l s='Optional but recommended. Without it the shop user is used with a READ ONLY session. Create a user with SELECT privilege only, e.g.:' mod='lmn_mcp'}
          </p>
          <pre>CREATE USER 'shop_ro'@'localhost' IDENTIFIED BY '...';
GRANT SELECT, SHOW VIEW ON `{$lmn.db_name|escape:'htmlall':'UTF-8'}`.* TO 'shop_ro'@'localhost';</pre>
          {if $lmn.db_status && !isset($lmn.db_status.error)}
            <p>
              {l s='Current state:' mod='lmn_mcp'}
              {if $lmn.db_status.dedicated_readonly_user}<span class="label label-success">{l s='dedicated user' mod='lmn_mcp'}</span>{else}<span class="label label-warning">{l s='shop user' mod='lmn_mcp'}</span>{/if}
              {if $lmn.db_status.read_only_session}<span class="label label-success">{l s='read-only session' mod='lmn_mcp'}</span>{else}<span class="label label-danger">{l s='read-only session unsupported' mod='lmn_mcp'}</span>{/if}
              {if $lmn.db_status.statement_timeout}<span class="label label-success">{l s='query timeout' mod='lmn_mcp'}</span>{else}<span class="label label-warning">{l s='no query timeout' mod='lmn_mcp'}</span>{/if}
              <span class="label label-default">{$lmn.db_status.server_version|escape:'htmlall':'UTF-8'}</span>
            </p>
          {/if}
        </div>
      </div>

      <hr>
      <h4>{l s='Extensions (each needs approval in this page)' mod='lmn_mcp'}</h4>

      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Data changes' mod='lmn_mcp'}</label>
        <div class="col-lg-9 form-inline">
          <label class="checkbox-inline"><input type="checkbox" name="LMN_MCP_ALLOW_WRITES" value="1" {if $lmn.settings.LMN_MCP_ALLOW_WRITES}checked{/if}> {l s='The assistant may propose INSERT/UPDATE/DELETE (dry run only; you approve, rows are backed up for undo)' mod='lmn_mcp'}</label>
          <br>{l s='max rows per change' mod='lmn_mcp'} <input type="number" min="1" max="100000" name="LMN_MCP_WRITE_MAX_ROWS" value="{$lmn.settings.LMN_MCP_WRITE_MAX_ROWS|intval}" class="form-control" style="width:100px">
        </div>
      </div>

      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Module uploads' mod='lmn_mcp'}</label>
        <div class="col-lg-9">
          <label class="checkbox-inline"><input type="checkbox" name="LMN_MCP_MODULE_INSTALL" value="1" {if $lmn.settings.LMN_MCP_MODULE_INSTALL}checked{/if}> {l s='Allow installing new modules' mod='lmn_mcp'}</label><br>
          <label class="checkbox-inline"><input type="checkbox" name="LMN_MCP_MODULE_UPGRADE" value="1" {if $lmn.settings.LMN_MCP_MODULE_UPGRADE}checked{/if}> {l s='Allow upgrading installed modules' mod='lmn_mcp'}</label>
          <input type="text" name="LMN_MCP_MODULE_PATTERN" value="{$lmn.settings.LMN_MCP_MODULE_PATTERN|escape:'htmlall':'UTF-8'}" class="form-control" placeholder="{l s='any module' mod='lmn_mcp'}" style="margin-top:6px;max-width:480px">
          <p class="help-block">{l s='Allowed modules: names separated by commas, * wildcard allowed (e.g. lmn_*, mymodule). Empty = any module. The connector never replaces itself.' mod='lmn_mcp'}</p>
        </div>
      </div>

      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Other' mod='lmn_mcp'}</label>
        <div class="col-lg-9">
          <label class="checkbox-inline"><input type="checkbox" name="LMN_MCP_ALLOW_DUMP" value="1" {if $lmn.settings.LMN_MCP_ALLOW_DUMP}checked{/if}> {l s='The assistant may download a database dump (anonymised according to the masking setting)' mod='lmn_mcp'}</label><br>
          <label class="checkbox-inline"><input type="checkbox" name="LMN_MCP_ALLOW_FILES" value="1" {if $lmn.settings.LMN_MCP_ALLOW_FILES}checked{/if}> {l s='The assistant may read files of modules, themes and overrides' mod='lmn_mcp'}</label>
        </div>
      </div>

      <div class="panel-footer">
        <button type="submit" name="submitLmnMcpSettings" class="btn btn-default pull-right"><i class="process-icon-save"></i> {l s='Save' mod='lmn_mcp'}</button>
      </div>
    </form>
  </div>

  {* ----------------------------------------------------------- audit log *}
  <div class="panel">
    <div class="panel-heading"><i class="icon-list"></i> {l s='Audit log (last 50)' mod='lmn_mcp'}</div>
    {if $lmn.log}
      <table class="table lmn-log">
        <thead><tr>
          <th>{l s='Time' mod='lmn_mcp'}</th><th>IP</th><th>{l s='Call' mod='lmn_mcp'}</th><th>{l s='Arguments' mod='lmn_mcp'}</th><th>{l s='Result' mod='lmn_mcp'}</th><th>ms</th><th>{l s='Rows' mod='lmn_mcp'}</th>
        </tr></thead>
        <tbody>
        {foreach $lmn.log as $row}
          <tr class="{if $row.status == 'denied'}danger{elseif $row.status == 'error'}warning{/if}">
            <td>{$row.date_add|escape:'htmlall':'UTF-8'}</td>
            <td>{$row.ip|escape:'htmlall':'UTF-8'}</td>
            <td>{$row.rpc_method|escape:'htmlall':'UTF-8'}{if $row.tool} <strong>{$row.tool|escape:'htmlall':'UTF-8'}</strong>{/if}</td>
            <td class="lmn-args">{$row.args|truncate:400:'…'|escape:'htmlall':'UTF-8'}</td>
            <td>{$row.status|escape:'htmlall':'UTF-8'}{if $row.message}<br><small>{$row.message|escape:'htmlall':'UTF-8'}</small>{/if}</td>
            <td>{$row.duration_ms|intval}</td>
            <td>{if $row.result_rows !== null}{$row.result_rows|intval}{/if}</td>
          </tr>
        {/foreach}
        </tbody>
      </table>
      <form method="post" action="{$lmn.form_action|escape:'htmlall':'UTF-8'}" onsubmit="return confirm('{l s='Delete the whole audit log?' mod='lmn_mcp' js=1}');">
        <button type="submit" name="submitLmnMcpClearLog" class="btn btn-default btn-sm"><i class="icon-trash"></i> {l s='Clear log' mod='lmn_mcp'}</button>
      </form>
    {else}
      <p>{l s='No requests yet.' mod='lmn_mcp'}</p>
    {/if}
  </div>
</div>

<script>
  (function () {
    var el = document.getElementById('lmn-remaining');
    if (!el) { return; }
    var left = parseInt(el.getAttribute('data-seconds'), 10);
    function tick() {
      if (left <= 0) { el.textContent = '0:00'; return; }
      var m = Math.floor(left / 60), s = left % 60;
      el.textContent = m + ':' + (s < 10 ? '0' : '') + s;
      left--;
      setTimeout(tick, 1000);
    }
    tick();
  })();
</script>
