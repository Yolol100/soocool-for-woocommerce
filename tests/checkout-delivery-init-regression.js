'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const source = fs.readFileSync(path.join(__dirname, '../assets/frontend/checkout-delivery.js'), 'utf8');

function mount(readyState, withJquery = false, blocks = []) {
  const listeners = {};
  let queries = 0;
  let checkoutUpdated = null;
  const document = {
    readyState,
    body: {},
    addEventListener(name, callback) {
      (listeners[name] || (listeners[name] = [])).push(callback);
    },
    querySelectorAll(selector) {
      assert.equal(selector, '.soocool-delivery-options');
      queries += 1;
      return blocks;
    }
  };
  const window = { setTimeout(callback) { callback(); } };
  if (withJquery) {
    window.jQuery = function (element) {
      assert.equal(element, document.body);
      return {
        on(name, callback) {
          assert.equal(name, 'updated_checkout');
          checkoutUpdated = callback;
        }
      };
    };
  }

  vm.runInNewContext(source, { document, window }, { filename: 'checkout-delivery.js' });

  return {
    listeners,
    queryCount: () => queries,
    replaceBlocks(next) { blocks = next; },
    click(target) {
      for (const callback of listeners.click || []) callback({ target });
    },
    triggerDOMContentLoaded() {
      for (const callback of listeners.DOMContentLoaded || []) {
        callback();
      }
    },
    triggerCheckoutUpdated() {
      assert.equal(typeof checkoutUpdated, 'function');
      checkoutUpdated();
    }
  };
}

// WordPress can load checkout scripts after DOMContentLoaded (e.g. async asset optimizers).
const complete = mount('complete');
assert.equal(complete.queryCount(), 1, 'Late-loaded checkout script must initialize immediately');
assert.equal((complete.listeners.DOMContentLoaded || []).length, 0);

const interactive = mount('interactive');
assert.equal(interactive.queryCount(), 1, 'Already parsed document must initialize immediately');

const loading = mount('loading', true);
assert.equal(loading.queryCount(), 0, 'Do not initialize before DOMContentLoaded');
assert.equal((loading.listeners.DOMContentLoaded || []).length, 1);
loading.triggerDOMContentLoaded();
assert.equal(loading.queryCount(), 1, 'Initialize exactly once after DOMContentLoaded');
loading.triggerCheckoutUpdated();
assert.equal(loading.queryCount(), 2, 'AJAX checkout fragment updates must reinitialize controls');

console.log('SooCool checkout initialization and refresh regression checks passed.');

// A date in another month has the hidden attribute. The normal label display
// rule must not override it and leave invisible-month cards in the grid.
for (const asset of ['checkout-delivery.css', 'checkout-delivery.min.css']) {
  const css = fs.readFileSync(path.join(__dirname, '../assets/frontend', asset), 'utf8');
  const hiddenRules = [...css.matchAll(/([^{}]+)\{([^{}]+)\}/g)];
  assert(hiddenRules.some(([, selector, declarations]) =>
    selector.split(',').some(s => s.trim() === '.soocool-delivery-day[hidden]') &&
    /(?:^|;)\s*display\s*:\s*none\s*(?:;|$)/.test(declarations)
  ), asset + ' must explicitly hide date cards from other months');
}
console.log('SooCool hidden date-card CSS regression checks passed.');

// Drive the real delegated month click and updated_checkout handlers with a
// minimal DOM double. Availability and checked state always come from PHP.
function checkoutRoot(dates, selected = '') {
  const rootAttributes = {};
  const root = {
    id: 'soocool-delivery-options',
    classList: { contains() { return false; }, toggle() {} },
    getAttribute(name) { return rootAttributes[name] || ''; },
    setAttribute(name, value) { rootAttributes[name] = value; },
    querySelectorAll(selector) {
      if (selector === '[data-soocool-delivery-month]') return days;
      assert.equal(selector, '[data-soocool-time-date]');
      return [];
    },
    querySelector(selector) {
      switch (selector) {
        case 'input[name="soocool_requested_delivery_date"]:checked':
          return days.find(day => day.input.checked)?.input || null;
        case 'input[name="soocool_requested_delivery_date"]:not(:disabled)':
          return days[0]?.input || null;
        case '[data-soocool-delivery-month]:not([hidden]) input:not(:disabled)':
          return days.find(day => !day.hidden)?.input || null;
        case '[data-soocool-month-prev]': return prev;
        case '[data-soocool-month-next]': return next;
        default: return null;
      }
    }
  };
  const days = dates.map(value => {
    const attributes = {
      'data-soocool-delivery-month': value.slice(0, 7),
      'data-soocool-delivery-month-label': value.slice(0, 7)
    };
    const day = {
      hidden: false,
      getAttribute(name) { return attributes[name] || ''; },
      setAttribute(name, value) { attributes[name] = value; },
      input: {
        value,
        checked: value === selected,
        closest(selector) {
          assert.equal(selector, '[data-soocool-delivery-month]');
          return day;
        },
        focus() { root.focusedDate = value; }
      }
    };
    return day;
  });
  function button(selector) {
    return {
      disabled: false,
      closest(query) {
        if (query === selector) return this;
        if (query === '.soocool-delivery-options') return root;
        return null;
      }
    };
  }
  const prev = button('[data-soocool-month-prev]');
  const next = button('[data-soocool-month-next]');
  root.prev = prev;
  root.next = next;
  root.month = () => root.getAttribute('data-soocool-active-month');
  root.visible = () => days.filter(day => !day.hidden).map(day => day.input.value);
  root.selected = () => days.find(day => day.input.checked)?.input.value || '';
  return root;
}

const dates = ['2026-12-03', '2026-12-05', '2027-02-01', '2027-02-04'];
const december = dates.slice(0, 2);
const february = dates.slice(2);
let root = checkoutRoot(dates, december[0]);
const calendar = mount('complete', true, [root]);
function refresh(nextRoot) {
  root = nextRoot;
  calendar.replaceBlocks([root]);
  calendar.triggerCheckoutUpdated();
}
assert.deepEqual(root.visible(), december, 'Initial selection sets the displayed month');
calendar.click(root.next);
assert.deepEqual(root.visible(), february, 'Skip excluded January');
assert.equal(root.focusedDate, february[0], 'Focus the first date of the next available month');
assert.equal(root.selected(), december[0], 'Browsing does not change the order date');
calendar.triggerCheckoutUpdated();
assert.deepEqual(root.visible(), february, 'Keep browsed month on same-DOM checkout refresh');
refresh(checkoutRoot(dates, december[0]));
assert.deepEqual(root.visible(), february, 'Keep browsed month when checkout HTML is replaced');
assert.equal(root.selected(), december[0], 'Do not change the posted selection on refresh');
calendar.click(root.prev);
refresh(checkoutRoot(dates, february[0]));
assert.deepEqual(root.visible(), february, 'A changed authoritative selection takes priority');
refresh(checkoutRoot(december, december[0]));
assert.deepEqual(root.visible(), december, 'Fall back when the remembered month disappears');
refresh(checkoutRoot(dates));
calendar.click(root.next);
refresh(checkoutRoot(dates));
assert.deepEqual(root.visible(), february, 'Preserve browsed month without any selected date');
refresh(checkoutRoot([]));
refresh(checkoutRoot(dates));
assert.deepEqual(root.visible(), december, 'No available dates clears remembered month');
calendar.click(root.next);
calendar.replaceBlocks([]);
calendar.triggerCheckoutUpdated();
refresh(checkoutRoot(dates));
assert.deepEqual(root.visible(), december, 'A removed checkout panel clears remembered month');
console.log('SooCool month browsing and checkout fragment state regression checks passed.');

