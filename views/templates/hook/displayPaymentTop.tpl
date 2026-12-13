{**
 * Copyright (C) 2024 Voucherly
 * 
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 * 
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 * 
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @author    Voucherly <info@voucherly.it>
 * @copyright 2024 Voucherly
 * @license   https://opensource.org/license/gpl-3-0/ GNU General Public License version 3 (GPL-3.0)
 *}

<div class="voucherly-payment-notice"{if $voucherlyNotice} data-voucherly-only="1"{/if}>
  {if $voucherlyNotice}
    <div class="alert {if $voucherlyNotice.blocked}alert-danger{else}alert-info{/if} voucherly-paid-info" role="{if $voucherlyNotice.blocked}alert{else}status{/if}"{if $voucherlyNotice.blocked} data-voucherly-blocked="1"{/if}>
      {$voucherlyNotice.message|escape:'html':'UTF-8'}
      <a href="#" role="button" class="voucherly-cancel-payment">{$voucherlyCancelLabel|escape:'html':'UTF-8'}</a>
    </div>
  {/if}
</div>
