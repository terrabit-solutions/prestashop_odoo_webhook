{**
 * Odoo Webhooks by Terrabit
 *
 * @author    Terrabit Solutions SRL
 * @copyright 2026 Terrabit Solutions SRL
 * @license   https://opensource.org/licenses/MIT MIT
 *}
<div class="panel">
  <div class="panel-heading"><i class="icon-time"></i> {l s='Cron' mod='tbodoowebhook'}</div>
  <p>{l s='Call this URL every 1 to 5 minutes from the crontab of the server. It sends what is waiting and retries what failed.' mod='tbodoowebhook'}</p>
  <pre>*/2 * * * * curl -fsS "{$tbodoo_cron_url|escape:'html':'UTF-8'}" &gt;/dev/null</pre>
  <p class="help-block">{l s='Keep this URL private: it contains the cron token.' mod='tbodoowebhook'}</p>
</div>

<div class="panel">
  <div class="panel-heading">
    <i class="icon-list"></i> {l s='Delivery log' mod='tbodoowebhook'}
    <span class="badge">{$tbodoo_counts.pending|intval} {l s='pending' mod='tbodoowebhook'}</span>
    <span class="badge badge-success">{$tbodoo_counts.delivered|intval} {l s='delivered' mod='tbodoowebhook'}</span>
    <span class="badge badge-danger">{$tbodoo_counts.failed|intval} {l s='failed' mod='tbodoowebhook'}</span>
  </div>

  <div class="btn-group" style="margin-bottom: 10px;">
    <a class="btn btn-default{if !$tbodoo_state} active{/if}" href="{$tbodoo_base_url|escape:'html':'UTF-8'}">{l s='All' mod='tbodoowebhook'}</a>
    <a class="btn btn-default{if $tbodoo_state == 'pending'} active{/if}" href="{$tbodoo_base_url|escape:'html':'UTF-8'}&amp;tbodoo_state=pending">{l s='Pending' mod='tbodoowebhook'}</a>
    <a class="btn btn-default{if $tbodoo_state == 'delivered'} active{/if}" href="{$tbodoo_base_url|escape:'html':'UTF-8'}&amp;tbodoo_state=delivered">{l s='Delivered' mod='tbodoowebhook'}</a>
    <a class="btn btn-default{if $tbodoo_state == 'failed'} active{/if}" href="{$tbodoo_base_url|escape:'html':'UTF-8'}&amp;tbodoo_state=failed">{l s='Failed' mod='tbodoowebhook'}</a>
  </div>

  {if $tbodoo_counts.failed}
    <form method="post" action="{$tbodoo_base_url|escape:'html':'UTF-8'}" style="display: inline-block; margin: 0 0 10px 10px;">
      <button type="submit" name="submitTbOdooRetryFailed" class="btn btn-warning">
        <i class="icon-refresh"></i> {l s='Retry all failed' mod='tbodoowebhook'}
      </button>
    </form>
  {/if}

  {if $tbodoo_rows}
    <div class="table-responsive">
      <table class="table">
        <thead>
          <tr>
            <th>#</th>
            <th>{l s='Created' mod='tbodoowebhook'}</th>
            <th>{l s='Event' mod='tbodoowebhook'}</th>
            <th>{l s='Order' mod='tbodoowebhook'}</th>
            <th>{l s='Shop' mod='tbodoowebhook'}</th>
            <th>{l s='Status' mod='tbodoowebhook'}</th>
            <th>{l s='Attempts' mod='tbodoowebhook'}</th>
            <th>HTTP</th>
            <th>{l s='Odoo response / error' mod='tbodoowebhook'}</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          {foreach from=$tbodoo_rows item=row}
            <tr>
              <td>{$row.id_tbodoo_queue|intval}</td>
              <td>{$row.date_add|escape:'html':'UTF-8'}</td>
              <td><code>{$row.event|escape:'html':'UTF-8'}</code></td>
              <td>
                {if $row.order_url}
                  <a href="{$row.order_url|escape:'html':'UTF-8'}">{$row.id_order|intval}</a>
                {/if}
              </td>
              <td>{$row.id_shop|intval}</td>
              <td>
                {if $row.state == 'delivered'}
                  <span class="label label-success">{l s='Delivered' mod='tbodoowebhook'}</span>
                {elseif $row.state == 'failed'}
                  <span class="label label-danger">{l s='Failed' mod='tbodoowebhook'}</span>
                {else}
                  <span class="label label-warning">{l s='Pending' mod='tbodoowebhook'}</span>
                  {if $row.attempts}<br><small>{l s='next try' mod='tbodoowebhook'} {$row.next_try|escape:'html':'UTF-8'}</small>{/if}
                {/if}
              </td>
              <td>{$row.attempts|intval}</td>
              <td>{if $row.http_code}{$row.http_code|intval}{/if}</td>
              <td style="max-width: 420px; word-break: break-word;">
                {if $row.error}<strong>{$row.error|escape:'html':'UTF-8'}</strong> {/if}
                <small>{$row.response|truncate:300:'…'|escape:'html':'UTF-8'}</small>
              </td>
              <td class="text-right">
                {if $row.state != 'delivered'}
                  <a class="btn btn-default btn-xs" href="{$tbodoo_base_url|escape:'html':'UTF-8'}&amp;tbodoo_retry={$row.id_tbodoo_queue|intval}">
                    <i class="icon-refresh"></i> {l s='Resend' mod='tbodoowebhook'}
                  </a>
                {/if}
              </td>
            </tr>
          {/foreach}
        </tbody>
      </table>
    </div>
  {else}
    <p>{l s='Nothing sent yet.' mod='tbodoowebhook'}</p>
  {/if}
  <p class="help-block">{l s='Delivered rows are kept 30 days, failed rows 90 days.' mod='tbodoowebhook'}</p>
</div>
