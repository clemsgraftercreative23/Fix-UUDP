/**
 * Exchange-rate field of the four travel forms: typing "16.500" used to become
 * 16,50 (the input handler cut the "decimals" to two digits), and correcting a
 * rate left the allowance that was already calculated at the old rate.
 *
 * Reads the method bodies straight out of the views, like
 * matched-files-for-row.test.js:
 *
 *   node tests/js/exchange-rate-input.test.js
 */
const assert = require('assert');
const fs = require('fs');
const path = require('path');

const VIEWS = ['create', 'add-item', 'create-overseas', 'add-item-overseas'];
const VIEW_DIR = path.join(__dirname, '..', '..', 'resources', 'views', 'reimbursement-travel');
const METHODS = [
    'normalizeEuropeanNumberString(s)', 'numericRate(val)', 'formatRateDisplay(val)',
    'onExchangeRateFocus(idx, event)', 'onExchangeRateInput(idx, event)', 'onExchangeRateBlur(idx, event)',
    'recalculateForCurrency(code, rate)', 'changeTrip(i)',
];

function method(src, signature) {
    const at = src.search(new RegExp('^\\s*' + signature.replace(/[()]/g, '\\$&') + ' \\{', 'm'));
    assert(at >= 0, 'method not found: ' + signature);
    let depth = 0;
    let i = src.indexOf('{', at);
    do {
        if (src[i] === '{') depth++;
        if (src[i] === '}') depth--;
        i++;
    } while (depth);
    return new Function('return function ' + src.slice(at, i).trim())();
}

let checks = 0;
for (const view of VIEWS) {
    const src = fs.readFileSync(path.join(VIEW_DIR, view + '.blade.php'), 'utf8');
    const vm = {
        rates: [{ code: 'IDR', rate: '1,00' }, { code: 'USD', rate: '15.000,00' }],
        trip_types: [{ id: 1, currency: 'IDR', allowance: 150000 }, { id: 2, currency: 'USD', allowance: 50 }],
        reimburses: [],
        recalculated: [],
        $set(target, key, value) { target[key] = value; },
        logExchangeRate() {},
        calculateTotal(i, a) { this.recalculated.push(i + '-' + a); },
    };
    METHODS.forEach((signature) => { vm[signature.split('(')[0]] = method(src, signature); });

    const type = (text) => {
        const target = { value: '' };
        vm.onExchangeRateFocus(1, { target });
        vm.onExchangeRateInput(1, { target }); // field cleared first
        for (const char of text) {
            target.value += char;
            vm.onExchangeRateInput(1, { target });
        }
        vm.onExchangeRateBlur(1, { target });
        assert.strictEqual(target.value, vm.rates[1].rate);
        return target.value;
    };

    const cases = { '16.500': '16.500,00', '16500': '16.500,00', '16.500,25': '16.500,25', '16500.25': '16.500,25', '139,88': '139,88', '104.5': '104,50', '16 500x': '16.500,00', '': '' };
    for (const text of Object.keys(cases)) {
        assert.strictEqual(type(text), cases[text], view + ': typed ' + JSON.stringify(text));
        checks++;
    }

    vm.reimburses = [
        { trip: '2', trip_allowance: '750.000,00', details: [{ currency: 'IDR' }, { currency: 'USD' }] },
        { trip: '1', trip_allowance: '150.000,00', details: [] },
    ];
    type('15.000');
    vm.recalculated = [];
    type('16.500');
    assert.strictEqual(vm.reimburses[0].trip_allowance, '825.000,00', view);
    assert.strictEqual(vm.reimburses[1].trip_allowance, '150.000,00', view);
    assert(vm.recalculated.includes('0-1'), view + ': USD row not recalculated');
    vm.recalculated = [];
    type('16.500');
    assert.deepStrictEqual(vm.recalculated, [], view + ': recalculated although the rate did not change');
    checks += 4;
}

console.log('OK (' + checks + ' checks across ' + VIEWS.length + ' views)');
