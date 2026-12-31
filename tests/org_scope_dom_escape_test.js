const fs = require('fs');
const path = require('path');

const sourcePath = path.join(__dirname, '..', 'includes', 'delete_risks_filters.php');
const src = fs.readFileSync(sourcePath, 'utf8');
const match = src.match(/function escapeHtmlAttr\(value\) \{[\s\S]*?\n        \}/);
if (!match) {
    console.error('FAIL: escapeHtmlAttr function not found in delete_risks_filters.php');
    process.exit(1);
}

eval(match[0]);

const cases = [
    [`O'Reilly`, 'O&#39;Reilly'],
    [`A"B`, 'A&quot;B'],
    [`A<B`, 'A&lt;B'],
    [`A>B`, 'A&gt;B'],
    [`A&B`, 'A&amp;B'],
];

let failures = 0;
for (const [input, expected] of cases) {
    const actual = escapeHtmlAttr(input);
    if (actual !== expected) {
        failures++;
        console.error(`FAIL: ${input} -> ${actual}, expected ${expected}`);
    } else {
        console.log(`PASS: ${input} escaped safely`);
    }
}

console.log(failures === 0 ? 'PASS' : 'FAIL');
process.exit(failures === 0 ? 0 : 1);
