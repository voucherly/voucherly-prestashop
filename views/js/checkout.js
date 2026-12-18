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

// Mounts the Voucherly.js component inside the selected Voucherly row of the payment step, or a wallet's button in place of Place order.
(function () {
  var cfg = window.voucherlyComponent;
  if (!cfg) {
    return;
  }

  var rows = {};
  cfg.rows.forEach(function (row) {
    rows[row.id] = row;
  });

  var mounted = null;
  var expressMounted = null;
  var pending = null;
  var mountAgain = false;
  var ready = null;

  function optionRow(optionId) {
    var form = document.querySelector('#pay-with-' + optionId + '-form [data-voucherly-row]');

    return form ? rows[form.getAttribute('data-voucherly-row')] || null : null;
  }

  function selected() {
    var input = document.querySelector('input[name="payment-option"]:checked');
    var row = input ? optionRow(input.id) : null;

    return row ? { optionId: input.id, row: row } : null;
  }

  // PrestaShop 9's one-page checkout module draws its own Pay button and validates and saves the whole page before it hands over to the payment form.
  var opc = !!document.getElementById('opc-pay-button');
  var opcFormValid = false;

  function confirmationButton() {
    return document.querySelector('#payment-confirmation button, .js-payment-confirmation button, #opc-pay-button');
  }

  function enableConfirmation() {
    if (opc) {
      // The one-page checkout locks its Pay button for good once it hands over to the payment form, and frees it only when the browser brings the page back from its cache.
      window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));

      return;
    }

    var button = confirmationButton();
    if (button) {
      button.classList.remove('disabled');
    }
  }

  function uncheckedCondition() {
    var conditions = document.querySelectorAll('#conditions-to-approve input[type="checkbox"], .js-conditions-to-approve input[type="checkbox"]');
    for (var i = 0; i < conditions.length; i++) {
      if (!conditions[i].checked) {
        return conditions[i];
      }
    }

    return null;
  }

  // The token depends on the customer, and the one-page checkout creates the guest after the page is drawn: it keeps PrestaShop's token up to date.
  function token() {
    return (window.prestashop && window.prestashop.static_token) || cfg.token;
  }

  function post(action, fields) {
    var body = new FormData();
    body.append('action', action);
    body.append('token', token());
    Object.keys(fields || {}).forEach(function (name) {
      body.append(name, fields[name]);
    });

    return fetch(cfg.url, { method: 'POST', body: body, credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(
      function (response) {
        return response
          .json()
          .catch(function () {
            return {};
          })
          .then(function (data) {
            if (!response.ok) {
              var error = new Error(data.message || cfg.unavailableMessage);
              error.data = data;
              throw error;
            }

            return data;
          });
      },
      function () {
        var error = new Error(cfg.unavailableMessage);
        error.data = {};
        throw error;
      }
    );
  }

  // The notice host is drawn by the module above the payment methods; a theme without displayPaymentTop gets one before the list.
  function noticeHost() {
    var host = document.querySelector('.voucherly-payment-notice');
    if (!host) {
      var list = document.querySelector('.payment-options, .payment-options__list');
      if (!list) {
        return null;
      }
      host = document.createElement('div');
      host.className = 'voucherly-payment-notice';
      list.parentNode.insertBefore(host, list);
    }

    return host;
  }

  function clearError() {
    var error = document.querySelector('.voucherly-payment-error');
    if (error) {
      error.parentNode.removeChild(error);
    }
  }

  function showError(message) {
    var host = noticeHost();
    clearError();
    if (!host || !message) {
      return;
    }

    var error = document.createElement('div');
    error.className = 'alert alert-danger voucherly-payment-error';
    error.setAttribute('role', 'alert');
    error.textContent = message;
    host.appendChild(error);
    error.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  // What is paid and what is left, with the way to cancel the payment; blocked when the cart no longer matches what is paid.
  function showPaidInfo(message, blocked) {
    var host = noticeHost();
    var info = document.querySelector('.voucherly-paid-info');
    if (info) {
      info.parentNode.removeChild(info);
    }
    if (!host || !message) {
      return;
    }

    info = document.createElement('div');
    info.className = 'alert ' + (blocked ? 'alert-danger' : 'alert-info') + ' voucherly-paid-info';
    info.setAttribute('role', blocked ? 'alert' : 'status');
    info.appendChild(document.createTextNode(message + ' '));
    var link = document.createElement('a');
    link.href = '#';
    link.setAttribute('role', 'button');
    link.className = 'voucherly-cancel-payment';
    link.textContent = cfg.cancelLabel;
    info.appendChild(link);
    host.insertBefore(info, host.firstChild);
  }

  function labelOf(optionId) {
    return document.querySelector('label[for="' + optionId + '"]');
  }

  // PrestaShop prints the option as plain text with one logo: the row gets its icons and, for the credit and the prepaid quota, the balance under its name.
  function decorateLabels() {
    document.querySelectorAll('[data-voucherly-row]').forEach(function (form) {
      var holder = form.closest('.js-payment-option-form');
      var row = rows[form.getAttribute('data-voucherly-row')];
      if (!holder || !row) {
        return;
      }

      var optionId = holder.id.replace(/^pay-with-/, '').replace(/-form$/, '');
      var label = labelOf(optionId);
      if (!label || label.querySelector('.voucherly_row_title')) {
        return;
      }

      var information = document.getElementById(optionId + '-additional-information');
      if (information) {
        information.classList.add('voucherly_additional_information');
      }

      label.textContent = '';
      label.classList.add('voucherly_row_label');
      label.parentNode.classList.add('voucherly_payment_option');

      var title = document.createElement('span');
      title.className = 'voucherly_row_title';
      var name = document.createElement('span');
      name.textContent = row.name;
      title.appendChild(name);
      label.appendChild(title);
      setNote(row.id, cfg.notes[row.id]);

      if (row.icons.length) {
        var icons = document.createElement('span');
        icons.className = 'voucherly_row_icons';
        row.icons.forEach(function (src) {
          var img = document.createElement('img');
          img.src = src;
          img.alt = '';
          img.className = 'voucherly_icon';
          icons.appendChild(img);
        });
        label.appendChild(icons);
      }
    });
  }

  function setNote(rowId, text) {
    var form = document.querySelector('[data-voucherly-row="' + rowId + '"]');
    var holder = form ? form.closest('.js-payment-option-form') : null;
    var label = holder ? labelOf(holder.id.replace(/^pay-with-/, '').replace(/-form$/, '')) : null;
    var title = label ? label.querySelector('.voucherly_row_title') : null;
    if (!title) {
      return;
    }

    var note = title.querySelector('.voucherly_row_note');
    if (note) {
      title.removeChild(note);
    }
    if (text) {
      note = document.createElement('small');
      note.className = 'voucherly_row_note';
      note.textContent = text;
      title.appendChild(note);
    }
  }

  // PrestaShop 1.7 lets no module drop the other payment options, so once part of the cart is paid they leave the page here; the module also refuses their orders.
  function hideOtherOptions() {
    if (!document.querySelector('.voucherly-payment-notice[data-voucherly-only]')) {
      return;
    }

    document.querySelectorAll('input[name="payment-option"]').forEach(function (input) {
      var moduleName = input.getAttribute('data-module-name');
      if (moduleName === 'voucherly') {
        return;
      }

      ['#' + input.id + '-container', '#' + input.id + '-additional-information', '#pay-with-' + input.id + '-form', '.js-payment-' + moduleName].forEach(function (selector) {
        document.querySelectorAll(selector).forEach(function (element) {
          element.parentNode.removeChild(element);
        });
      });
    });
  }

  function reloadCheckout() {
    // A plain reload would post the last checkout step again.
    window.location.assign(window.location.pathname + window.location.search);
  }

  function onPartial() {
    // The page drawn again shows what is paid and what is left above the payment methods, and the customer picks the row for the rest.
    reloadCheckout();
  }

  function onError(e) {
    enableConfirmation();
    if (e && e.message) {
      showError(e.message);
    }
  }

  // Called while the component is locked: Place order checks the terms and confirms the order first.
  function confirmOrder() {
    var condition = uncheckedCondition();
    if (condition) {
      condition.reportValidity();

      return;
    }

    var button = confirmationButton();
    if (button) {
      button.click();
    }
  }

  function unmountElement() {
    if (mounted) {
      window.Voucherly.destroyComponent('element');
      mounted = null;
    }
  }

  function unmountExpress() {
    if (expressMounted) {
      window.Voucherly.destroyComponent('express');
      expressMounted = null;
    }
    showWalletUnavailable(false);
  }

  // Voucherly.js reports 0 when the provider shows no button on this device, and leaves its frame's space empty.
  function showWalletUnavailable(unavailable) {
    var container = document.getElementById('voucherly-wallet');
    var message = document.querySelector('.voucherly-wallet-unavailable');
    if (message) {
      message.parentNode.removeChild(message);
    }
    if (!container) {
      return;
    }

    container.hidden = unavailable;
    if (unavailable) {
      message = document.createElement('div');
      message.className = 'alert alert-info voucherly-wallet-unavailable';
      message.setAttribute('role', 'status');
      message.textContent = cfg.walletUnavailableMessage;
      container.parentNode.insertBefore(message, container.nextSibling);
    }
  }

  function mountElement(current, paymentId) {
    var containerId = 'voucherly-component-' + current.row.id;
    var container = document.getElementById(containerId);
    if (!container || (mounted && mounted.containerId === containerId && mounted.paymentId === paymentId && container.childElementCount > 0)) {
      return;
    }

    unmountElement();

    var resolveReady;
    ready = new Promise(function (resolve) {
      resolveReady = resolve;
    });

    window.Voucherly.init(
      {
        publicKey: cfg.publicKey,
        paymentId: paymentId,
        containerId: containerId,
        baseUrl: cfg.baseUrl || undefined,
        redirect: 'always',
        returnUrl: cfg.returnUrl,
        onReady: function (e) {
          resolveReady();
          // Voucherly no longer writes what meal vouchers can pay inside the component: the meal-voucher row's label shows it, as the component reports it.
          var summary = e && e.mealVoucherSummary;
          if (current.row.id === 'MealVoucher') {
            setNote('MealVoucher', summary ? summary.text : null);
          }
        },
        // A payment started inside the component before the customer confirms the order would skip the terms and the cart check.
        onLockedAttempt: confirmOrder,
        onPaymentPartialComplete: onPartial,
        onPaymentError: onError,
      },
      { showSubmitButton: false, locked: true, paymentGateways: { allowed: current.row.allowed, savedPaymentMethods: { save: cfg.saveOffer } } }
    );
    mounted = { containerId: containerId, paymentId: paymentId };
  }

  // Runs in the click that opens the wallet sheet, which must open at once: the page checks only its own conditions, and the server the rest when the order is confirmed.
  function walletFormIsComplete() {
    var condition = uncheckedCondition();
    if (condition) {
      condition.reportValidity();

      return false;
    }

    if (opc && !opcFormValid) {
      // Run for its messages only: with the page incomplete the one-page checkout points at what is missing and saves nothing.
      window.ps_onepagecheckout.submitBeforePayment();

      return false;
    }

    return true;
  }

  // The one-page checkout saves the customer, the addresses and the accepted terms only when asked, and a wallet pays without its Pay button.
  function saveOnePageCheckout() {
    if (!opc) {
      return Promise.resolve();
    }

    return Promise.resolve(window.ps_onepagecheckout.submitBeforePayment()).then(function () {
      if (!opcFormValid) {
        throw new Error(cfg.orderFailedMessage);
      }
    });
  }

  // Called after the customer approves in the sheet and before Voucherly charges: a refusal closes the sheet with nothing charged.
  function placeWalletOrder() {
    clearError();

    return saveOnePageCheckout()
      .then(function () {
        return post('confirm', { wallet: '1' });
      })
      .then(
      function () {
        return undefined;
      },
      function (e) {
        if (e.data && e.data.cartUrl) {
          window.location.assign(e.data.cartUrl);
        } else {
          showError(e.message);
        }

        throw new Error(e.message || cfg.orderFailedMessage);
      }
    );
  }

  function mountExpress(current, paymentId) {
    var container = document.getElementById('voucherly-wallet');
    if (!container) {
      showError(cfg.unavailableMessage);

      return;
    }
    if (expressMounted && expressMounted.rowId === current.row.id && expressMounted.paymentId === paymentId && container.childElementCount > 0) {
      return;
    }

    window.Voucherly.destroyComponent('express');
    showWalletUnavailable(false);
    window.Voucherly.initExpress(
      {
        publicKey: cfg.publicKey,
        paymentId: paymentId,
        containerId: container.id,
        baseUrl: cfg.baseUrl || undefined,
        redirect: 'always',
        returnUrl: cfg.returnUrl,
        onWalletClick: walletFormIsComplete,
        onWalletConfirm: placeWalletOrder,
        onResize: function (height) {
          showWalletUnavailable(0 === height);
        },
        onPaymentPartialComplete: onPartial,
        onPaymentError: onError,
      },
      { paymentGateways: { allowed: current.row.allowed } }
    );
    expressMounted = { rowId: current.row.id, paymentId: paymentId };
  }

  function mount() {
    var current = selected();
    var wallet = current && current.row.express;

    if (!current || wallet) {
      unmountElement();
    }
    if (!wallet) {
      unmountExpress();
    }
    clearError();
    if (!current) {
      return;
    }

    // Concurrent requests would each create a Payment, and the cart would keep only one of them.
    if (pending) {
      mountAgain = true;

      return;
    }

    if (!window.Voucherly) {
      showError(cfg.unavailableMessage);

      return;
    }

    pending = post('payment')
      .then(
        function (data) {
          var now = selected();
          if (mountAgain || !now || now.optionId !== current.optionId) {
            return;
          }

          showPaidInfo(data.paidMessage || null, false);
          if (wallet) {
            mountExpress(current, data.paymentId);
          } else {
            mountElement(current, data.paymentId);
          }
        },
        function (e) {
          // The component of a Payment that no longer matches the cart must not stay payable.
          if (e.data && e.data.cancellable) {
            unmountElement();
            unmountExpress();
            showPaidInfo(e.message, true);
          } else {
            showError(e.message);
          }
        }
      )
      .then(function () {
        pending = null;
        if (mountAgain) {
          mountAgain = false;
          mount();
        }
      });
  }

  // PrestaShop submits the selected option's form once the terms are accepted: the order is confirmed, then the component is unlocked and pays.
  function pay() {
    clearError();

    post('confirm')
      .then(function () {
        // A component still mounting, after a row switch, would never answer the submission.
        return Promise.resolve(pending).then(function () {
          return ready;
        });
      })
      .then(
        function () {
          window.Voucherly.configure('element', { locked: false });

          return window.Voucherly.submit().then(
            function (result) {
              // A closed Payment takes the page to the return URL; anything else, such as a card the component rejected or the top-up panel left open, leaves the customer here to try again.
              // Locked again, the component pays only through Place order, which checks the cart against the Payment first.
              if (!result || result.status !== 'done') {
                window.Voucherly.configure('element', { locked: true });
              }
              enableConfirmation();
            },
            function () {
              window.Voucherly.configure('element', { locked: true });
              enableConfirmation();
              showError(cfg.unavailableMessage);
            }
          );
        },
        function (e) {
          enableConfirmation();
          if (e.data && e.data.cartUrl) {
            window.location.assign(e.data.cartUrl);
          } else if (e.data && e.data.cancellable) {
            unmountElement();
            showPaidInfo(e.message, true);
          } else {
            showError(e.message);
          }
        }
      );
  }

  function bindForms() {
    document.querySelectorAll('form.voucherly-row-form').forEach(function (form) {
      // A property and not a listener: PrestaShop submits the form with jQuery, which runs inline handlers and skips the native submission when they answer false.
      form.onsubmit = function () {
        pay();

        return false;
      };
    });
  }

  // The one-page checkout has validated and saved the page and checked the cart, and is about to post the row's form with a call that skips its submit handlers.
  function onOpcFinalSubmit() {
    var current = selected();
    if (!current || current.row.express) {
      return;
    }

    var form = document.querySelector('#pay-with-' + current.optionId + '-form form');
    if (form && form.parentNode) {
      // A form out of the document cannot be submitted, so the posting that follows this event does nothing.
      var parent = form.parentNode;
      var next = form.nextSibling;
      parent.removeChild(form);
      window.setTimeout(function () {
        parent.insertBefore(form, next);
      }, 0);
    }

    pay();
  }

  // The one-page checkout draws the payment methods again whenever the address, the carrier or the cart changes.
  function onOpcPaymentMethods() {
    hideOtherOptions();
    decorateLabels();
    bindForms();
    mount();
  }

  function bindOnePageCheckout() {
    if (!opc || !window.prestashop || typeof window.prestashop.on !== 'function') {
      return;
    }

    window.prestashop.on('opcFormValidated', function (e) {
      opcFormValid = !!(e && e.isValid);
    });
    window.prestashop.on('opcFinalSubmitStarted', onOpcFinalSubmit);
    window.prestashop.on('opcPaymentMethodsUpdated', onOpcPaymentMethods);
    window.prestashop.on('opcPaymentMethodsRefreshed', onOpcPaymentMethods);
  }

  function cancelPayment() {
    if (!window.confirm(cfg.cancelConfirm)) {
      return;
    }

    var form = document.createElement('form');
    form.method = 'post';
    form.action = cfg.url;
    [
      ['action', 'cancel'],
      ['token', token()],
    ].forEach(function (field) {
      var input = document.createElement('input');
      input.type = 'hidden';
      input.name = field[0];
      input.value = field[1];
      form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
  }

  function init() {
    hideOtherOptions();
    decorateLabels();
    bindForms();
    bindOnePageCheckout();

    document.addEventListener('change', function (e) {
      if (e.target && e.target.name === 'payment-option') {
        mount();
      }
    });
    document.addEventListener('click', function (e) {
      var link = e.target && e.target.closest ? e.target.closest('.voucherly-cancel-payment') : null;
      if (link) {
        e.preventDefault();
        cancelPayment();
      }
    });

    mount();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
