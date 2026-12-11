// Tests for the group-capacity check of new_one3.html (findCapacityShortfall / maxVehiclesPlaced).
// Run:  node tests/capacity/run.js      (from the reservations folder; no browser, no server)
//
// How it works: the functions are cut out of the page's own <script> by name and run in a sandbox, so the test
// exercises the real code, not a copy. fixture.json holds the pools the engine wrote for the owner's scenario:
// all 7 m pitches busy and two 7.5 m pitches free, on three nights: 10/12/2026 with no 9 m pitch free, 12/12/2026 with
// three and 14/12/2026 with five (7.2 and 7.4 m may overflow onto the 9 m pitches, keeping two back: the owner's exception).
'use strict';
const fs = require('fs'), path = require('path'), vm = require('vm');

const html = fs.readFileSync(path.join(__dirname, '..', '..', 'main', 'new_one3.html'), 'utf8');
const between = (from, to) => { const a = html.indexOf(from), b = html.indexOf(to); if (a < 0 || b < a) throw new Error('marker not found: ' + from); return html.slice(a, b); };
const code = between('function parseDateFromInput', 'function showLengthRestrictionModal')
           + between('function maxVehiclesPlaced', '// The popup content for a shortfall');
const fixture = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixture.json'), 'utf8'));

const ctx = { lengthPools: null, chosen: [], Math, Date, parseFloat, Array, Number };
vm.createContext(ctx);
vm.runInContext(code + '\nfunction selectedVehicleLengths() { return chosen; }', ctx);
ctx.lengthPools = { reserve: fixture.reserve, buckets: fixture.buckets, nights: fixture.nights };

let failures = 0;
function check(label, lengths, arrival, departure, expectedFit) {   // expectedFit: null = the group fits, else vehicles that fit
  ctx.chosen = lengths.map(Number);
  const r = vm.runInContext('findCapacityShortfall', ctx)(arrival, departure);
  const actual = r === null ? null : r.fit;
  const ok = actual === expectedFit;
  if (!ok) failures++;
  console.log((ok ? 'PASS  ' : 'FAIL  ') + label + (ok ? '' : `  (expected ${expectedFit}, got ${actual})`));
}
const night = [new Date(2026, 11, 10, 15, 0), new Date(2026, 11, 11)];            // sleeps the night of 10/12 (no 9 m pitch free)
const night12 = [new Date(2026, 11, 12, 15, 0), new Date(2026, 11, 13)];          // sleeps the night of 12/12 (three 9 m pitches free)

check('owner case: 7.0 + 7.4 + 7.4 -> 3 vehicles on 2 pitches, only 2 fit', ['7.0', '7.4', '7.4'], ...night, 2);
check('7.0 + 7.4: the 7.0 overflows onto one 7.5 pitch, the 7.4 takes the other', ['7.0', '7.4'], ...night, null);
check('same group, other order: 7.4 + 7.0 gives the same answer', ['7.4', '7.0'], ...night, null);
check('7.4 x 3: two 7.5 m pitches and no 9 m: the last own pitch is kept back, so only 1 fits (owner, 29/11/2026)', ['7.4', '7.4', '7.4'], ...night, 1);
check('7.0 x 2: one overflow only (the last 7.5 pitch is kept back)', ['7.0', '7.0'], ...night, 1);
check('7.0 alone: one overflow allowed', ['7.0'], ...night, null);
check('7.2 + 7.4: two 7.5 m pitches and no 9 m: only 1 fits (the engine blocks a single guest at the last one)', ['7.2', '7.4'], ...night, 1);
check('7.4 alone: two 7.5 m pitches left, one may be booked', ['7.4'], ...night, null);
check('7.0 + 7.4 + 7.6: the 9 m pool is empty, the 7.6 cannot be placed', ['7.0', '7.4', '7.6'], ...night, 2);
check('5.0 x 4: the 5.5 m pool has plenty', ['5.0', '5.0', '5.0', '5.0'], ...night, null);
check('stay that starts the day after the listed night: not checked', ['7.0', '7.4', '7.4'], new Date(2026, 11, 11, 15, 0), new Date(2026, 11, 12), null);
check('stay that leaves ON the listed day sleeps no listed night', ['7.0', '7.4', '7.4'], new Date(2026, 11, 8, 15, 0), new Date(2026, 11, 10), null);
check('stay that includes the night among others', ['7.0', '7.4', '7.4'], new Date(2026, 11, 9, 15, 0), new Date(2026, 11, 12), 2);

// ── The overflow exception: 7.2 and 7.4 m may use the 9 m pitches once the 7.5 m ones are full, keeping TWO 9 m pitches back (reserve 2) ──
// Night 12/12: 7.5 m x2 free, 9 m x3 free  -> 7.2/7.4 m may overflow onto 3 - 2 = 1 nine-metre pitch.
// Night 14/12: 7.5 m x2 free, 9 m x5 free  -> they may overflow onto 5 - 2 = 3 nine-metre pitches.
const night14 = [new Date(2026, 11, 14, 15, 0), new Date(2026, 11, 15)];
check('exception, 3 nine-metre free: 7.4 x 3 -> two on the 7.5 m pitches, the third on a 9 m pitch (3 - 2 reserve = 1 allowed)', ['7.4', '7.4', '7.4'], ...night12, null);
check('exception, 3 nine-metre free: 7.4 x 4 -> only 3 fit (the old reserve of 1 would have let all 4 in)', ['7.4', '7.4', '7.4', '7.4'], ...night12, 3);
check('exception, 3 nine-metre free: 7.0 + 7.4 x 3 -> 3 fit (placement is searched: the 7.0 takes a 7.5 m pitch)', ['7.0', '7.4', '7.4', '7.4'], ...night12, 3);
check('exception, 3 nine-metre free: 7.8 x 2 + 7.4 x 2 -> the 7.8 own 9 m pitches, the 7.4 own 7.5 m pitches', ['7.8', '7.8', '7.4', '7.4'], ...night12, null);
check('exception, 3 nine-metre free: 7.8 x 3 + 7.4 -> two 7.8 take 9 m pitches, the LAST 9 m pitch is kept back; the 7.4 takes a 7.5 m pitch: 3 of 4 fit', ['7.8', '7.8', '7.8', '7.4'], ...night12, 3);
check('exception: 7.0 x 2 -> the exception is not for 7.0 m: one overflow only', ['7.0', '7.0'], ...night12, 1);
check('exception, 5 nine-metre free: 7.4 x 4 -> two own, two overflow (5 - 2 = 3 allowed)', ['7.4', '7.4', '7.4', '7.4'], ...night14, null);
check('exception, 5 nine-metre free: 7.0 + 7.4 x 3 -> the 7.0 takes a 7.5 m pitch, two 7.4 take 9 m pitches', ['7.0', '7.4', '7.4', '7.4'], ...night14, null);
check('exception: a stay over 10/12 and 12/12 is judged by the tighter night (10/12 has no 9 m free: only 1 fits)', ['7.4', '7.4', '7.4'], new Date(2026, 11, 10, 15, 0), new Date(2026, 11, 13), 1);

// ── The last own pitch is kept back (owner, 29/11/2026): ONE 7.5 m pitch free and no 9 m pitch free on 16/12, the case of the map of 05/12 ──
const night16 = [new Date(2026, 11, 16, 15, 0), new Date(2026, 11, 17)];
check('7.4 alone, ONE 7.5 m pitch free and no 9 m: refused (the engine writes a block for it; the group check agrees)', ['7.4'], ...night16, 0);
check('7.0 alone: its own 7 m pitches are all taken and the single 7.5 m pitch is the reserve: refused', ['7.0'], ...night16, 0);
check('5.0 alone: plenty of 5.5 m pitches', ['5.0'], ...night16, null);
check('7.8 alone: no 9 m pitch at all', ['7.8'], ...night16, 0);
check('5.0 + 7.4: the 5.0 fits, the 7.4 does not', ['5.0', '7.4'], ...night16, 1);
ctx.lengthPools = null;
check('config without lengthPools (older engine): nothing is checked', ['7.0', '7.4', '7.4'], ...night, null);

console.log(failures === 0 ? '\nAll tests passed.' : `\n${failures} test(s) failed.`);
process.exit(failures === 0 ? 0 : 1);
