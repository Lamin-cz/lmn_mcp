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
        {if $lmn.token_hint}
          &mdash; {l s='token ending with' mod='lmn_mcp'} <code>…{$lmn.token_hint|escape:'htmlall':'UTF-8'}</code>
        {/if}
      {else}
        <span class="lmn-dot lmn-off"></span>
        <strong>{l s='Inactive' mod='lmn_mcp'}</strong> &mdash; {l s='the endpoint refuses all requests.' mod='lmn_mcp'}
      {/if}
    </div>

    <div class="lmn-actions">
      <form method="post" action="{$lmn.form_action|escape:'htmlall':'UTF-8'}">
        <button type="submit" name="submitLmnMcpActivate" class="btn btn-primary"
          {if $lmn.active}onclick="return confirm('{l s='This creates a new token and disconnects the current client. Continue?' mod='lmn_mcp' js=1}');"{/if}>
          <i class="icon-play"></i>
          {if $lmn.active}{l s='New token' mod='lmn_mcp'}{else}{l s='Activate' mod='lmn_mcp'}{/if}
          ({$lmn.settings.LMN_MCP_DURATION|intval} min)
        </button>
      </form>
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
    </div>

    {if $lmn.new_token}
      <hr>
      <p><strong>{l s='Token (shown only once):' mod='lmn_mcp'}</strong></p>
      <div class="lmn-token" id="lmn-token">{$lmn.new_token|escape:'htmlall':'UTF-8'}</div>
      <p class="help-block">{l s='Only a hash is stored in the shop. If you lose the token, generate a new one.' mod='lmn_mcp'}</p>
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
    <p class="help-block">{l s='After a new token is generated, update it in the client. When the session expires, the client simply stops getting answers.' mod='lmn_mcp'}</p>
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
