/**
 * Menghapus satu baris di form Driver / Entertainment:
 *  - attachments[n] dan keep_attachment_ids[n] harus ikut bergeser bersama
 *    toll[] / amount[], kalau tidak bukti baris berikutnya hilang saat disimpan;
 *  - total harus dihitung ulang;
 *  - chip "Step 1" Entertainment harus tetap menunjuk baris yang benar.
 *
 *   node tests/js/claim-row-removal.test.js
 */
const assert = require('assert');
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..');

// --- DOM & jQuery secukupnya untuk reimbursement-driver-upload.js ---
let rows = [];
let chips = [];

function input(name) {
    return { name: name };
}

function row(label, names) {
    const inputs = names.map(input);
    return {
        label: label,
        inputs: inputs,
        querySelectorAll() {
            return inputs.filter((i) => /^(attachments\[|keep_attachment_ids)/.test(i.name));
        },
        remove() {
            rows = rows.filter((r) => r !== this);
        },
    };
}

function chip(name, rowNo) {
    return {
        name: name,
        rowNo: String(rowNo),
        getAttribute() { return this.rowNo; },
        setAttribute(_, value) { this.rowNo = value; },
        remove() { chips = chips.filter((c) => c !== this); },
    };
}

global.window = {};
global.document = {
    querySelectorAll(selector) {
        return selector.indexOf('fieldGroup') >= 0 ? rows : chips.slice();
    },
};
global.$ = (el) => ({ 0: el, remove() { el.remove(); } });
require(path.join(ROOT, 'public', 'js', 'reimbursement-driver-upload.js'));
const Upload = global.window.DriverUpload;

// --- 1. nomor baris & chip setelah baris ke-2 dihapus ---
rows = [
    row('A', ['toll[]', 'keep_attachment_ids_present[0]', 'keep_attachment_ids[0][]']),
    row('B', ['toll[]', 'attachments[1][]']),
    row('C', ['toll[]', 'keep_attachment_ids_present[2]', 'keep_attachment_ids[2][]', 'attachments[2][]']),
    row('D', ['toll[]', 'attachments[3][]', 'attachments[3][]']),
];
chips = [chip('a', 1), chip('b', 2), chip('c', 3), chip('d1', 4), chip('d2', 4)];

Upload.removeRow(rows[1]);

assert.deepStrictEqual(rows.map((r) => [r.label, r.inputs.map((i) => i.name)]), [
    ['A', ['toll[]', 'keep_attachment_ids_present[0]', 'keep_attachment_ids[0][]']],
    ['C', ['toll[]', 'keep_attachment_ids_present[1]', 'keep_attachment_ids[1][]', 'attachments[1][]']],
    ['D', ['toll[]', 'attachments[2][]', 'attachments[2][]']],
]);
assert.deepStrictEqual(chips.map((c) => [c.name, c.rowNo]), [['a', '1'], ['c', '2'], ['d1', '3'], ['d2', '3']]);

// Klik ganda pada tombol yang barisnya sudah hilang tidak menghapus baris lain.
Upload.removeRow({ remove() { throw new Error('tidak boleh dihapus'); } });
assert.strictEqual(rows.length, 3);

// --- 2. tombol "-" di keempat form memakai removeRow() lalu menghitung ulang total ---
['reimbursement-driver/index', 'reimbursement-driver/detail', 'reimbursement-entertaiment/index', 'reimbursement-entertaiment/detail'].forEach((view) => {
    const src = fs.readFileSync(path.join(ROOT, 'resources', 'views', view + '.blade.php'), 'utf8');
    const handlers = src.match(/\$\("body"\)\.on\("click",\s*"\.remove-item",\s*function\(\)\s*\{[\s\S]*?\n\s*\}\);/g) || [];
    assert.strictEqual(handlers.length, 1, view + ': tombol hapus baris harus terpasang tepat sekali');

    const body = handlers[0].replace(/^[^{]*\{/, '').replace(/\}\);$/, '');
    const calls = [];
    const fake$ = (sel) => ({
        closest: () => 'row',
        first: () => ({ trigger: (type) => calls.push(sel + ':' + type) }),
    });
    new Function('window', '$', 'change_price', 'etRefreshTopEvidenceChips', body)(
        { DriverUpload: { removeRow: (r) => calls.push('remove ' + r) } },
        fake$,
        () => calls.push('total'),
        () => calls.push('chips')
    );
    assert.deepStrictEqual(calls, view.indexOf('driver') >= 0
        ? ['remove row', 'total']
        : ['remove row', 'chips', '.change-amount:change'], view);

    // Handler harus berada di luar .addMore, kalau tidak baris tersimpan tidak bisa dihapus.
    const addMore = src.indexOf('$(".addMore").click(function');
    const at = src.indexOf(handlers[0]);
    const nested = at > addMore && src.slice(addMore, at).split('\n').every((l) => !/^\s{0,10}\}\);\s*$/.test(l));
    assert.strictEqual(nested, false, view + ': handler hapus baris jangan dipasang di dalam .addMore');
});

// --- 3. chip file tersimpan memakai baris asalnya, bukan urutannya ---
const detail = fs.readFileSync(path.join(ROOT, 'resources/views/reimbursement-entertaiment/detail.blade.php'), 'utf8');
const seed = detail.slice(detail.indexOf('function etSeedChipsFromSaved'), detail.indexOf('function etTopDropzoneTargetRow'));
assert.ok(/\.attr\('data-row', String\(rowIdx \+ 1\)\)/.test(seed), 'chip file tersimpan harus membawa nomor barisnya');

console.log('ok');
