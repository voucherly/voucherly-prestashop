/**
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
 */

// Shows in the address form the choice of document only when the customer asks for the invoice, and only the invoice data of that document.
(function () {
  var DOCUMENT = 'voucherly_document';
  var INVOICE = 'voucherly_invoice';
  var INVOICE_ADDRESS = 'invoice_';
  var FIELDS = {
    voucherly_tax_code: 'person',
    vat_number: 'company',
    voucherly_sdi: 'company',
    voucherly_pec: 'company'
  };

  function row(input) {
    return input.closest('.form-group, .mb-3') || input.parentElement;
  }

  function show(input, shown) {
    // The theme's rows set their own display, which the hidden attribute does not override.
    row(input).style.display = shown ? '' : 'none';
  }

  function hideComment(input, hidden) {
    var comment = row(input).querySelector('.form-control-comment, .form-text');
    if (comment) {
      comment.style.visibility = hidden ? 'hidden' : '';
    }
  }

  function documents() {
    return document.querySelectorAll('select[name$="' + DOCUMENT + '"]');
  }

  function prefixOf(select) {
    return select.name.slice(0, select.name.length - DOCUMENT.length);
  }

  // The fields of one address: the One Page Checkout of PrestaShop 9.2 keeps a second copy of them in a hidden modal of the same form.
  function scopeOf(select) {
    var scope = select;
    while (scope.tagName !== 'FORM' && scope.parentElement && scope.parentElement.querySelectorAll('select[name="' + select.name + '"]').length < 2) {
      scope = scope.parentElement;
    }

    return scope;
  }

  // The "Invoice to" of the address an invoice field belongs to.
  function documentOf(input) {
    var selector = 'select[name="' + input.name.slice(0, input.name.lastIndexOf('voucherly_')) + DOCUMENT + '"]';
    var node = input.parentElement;
    while (node && !node.querySelector(selector)) {
      node = node.parentElement;
    }

    return node ? node.querySelector(selector) : null;
  }

  // In the One Page Checkout the invoice data go with the invoice address when it is a separate one, so the delivery address does not ask for them.
  function isSeparateInvoiceAddress(select) {
    if ('' !== prefixOf(select) || !select.form || !select.form.querySelector('select[name="' + INVOICE_ADDRESS + DOCUMENT + '"]')) {
      return false;
    }

    var node = select.parentElement;
    while (node && node !== select.form && !node.querySelector('input[name="use_same_address"]')) {
      node = node.parentElement;
    }
    var sameAddress = node ? node.querySelector('input[name="use_same_address"]') : null;

    return !!sameAddress && !sameAddress.checked;
  }

  function apply(select) {
    var scope = scopeOf(select);
    var prefix = prefixOf(select);
    var field = function (name) {
      return scope.querySelector('[name="' + prefix + name + '"]');
    };

    var separate = isSeparateInvoiceAddress(select);
    // Without the box Voucherly always issues the invoice.
    var request = field(INVOICE);
    if (request && separate) {
      request.checked = false;
    }
    var requested = !separate && (!request || request.checked);
    var chosen = requested ? select.value : null;

    if (request) {
      show(request, !separate);
      // An unticked box is the receipt, so it is not "optional".
      hideComment(request, true);
    }
    show(select, requested);

    Object.keys(FIELDS).forEach(function (name) {
      var input = field(name);
      if (input) {
        show(input, FIELDS[name] === chosen);
      }
    });

    // An invoice needs these fields, which PrestaShop marks as optional; the codice fiscale shows only when it is needed.
    var required = { company: 'company', vat_number: 'company', voucherly_tax_code: 'person' };
    Object.keys(required).forEach(function (name) {
      var input = field(name);
      if (input) {
        hideComment(input, required[name] === chosen);
      }
    });
  }

  function applyAll() {
    documents().forEach(apply);
  }

  // The customer's choice per address, kept for the redraw on a change of country: PrestaShop draws the form again from the stored address and restores only the text inputs.
  var chosenBefore = {};

  function remember(select) {
    var request = scopeOf(select).querySelector('input[name="' + prefixOf(select) + INVOICE + '"]');
    chosenBefore[prefixOf(select)] = { document: select.value, requested: request ? request.checked : null };
  }

  function restore() {
    documents().forEach(function (select) {
      var chosen = chosenBefore[prefixOf(select)];
      if (!chosen || null === select.offsetParent) {
        return;
      }
      var request = scopeOf(select).querySelector('input[name="' + prefixOf(select) + INVOICE + '"]');
      select.value = chosen.document;
      if (request && null !== chosen.requested) {
        request.checked = chosen.requested;
      }
    });
  }

  document.addEventListener('change', function (e) {
    var name = e.target && e.target.name ? e.target.name : '';
    if ('use_same_address' === name) {
      applyAll();
    } else if (name.slice(-DOCUMENT.length) === DOCUMENT || name.slice(-INVOICE.length) === INVOICE) {
      var select = DOCUMENT === name.slice(-DOCUMENT.length) ? e.target : documentOf(e.target);
      if (select) {
        remember(select);
        apply(select);
      }
    }
  });

  if (window.prestashop && typeof window.prestashop.on === 'function') {
    window.prestashop.on('updatedAddressForm', function () {
      restore();
      applyAll();
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', applyAll);
  } else {
    applyAll();
  }
})();
