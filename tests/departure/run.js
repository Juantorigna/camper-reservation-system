// Tests for the departure limits of new_one3.html (findDepartureLimit / departureLimitMessage).
// Run:  node tests/departure/run.js      (from the reservations folder; no browser, no server)
//
// Same method as tests/capacity/run.js: the functions are cut out of the page's own <script> by name and run in a sandbox,
// so the test exercises the real code, not a copy. The limits are the ones the engine wrote for the owner's case:
// the last 7.5 m pitch is free on the night of 05/12/2026 and gets a guest on 06/12 at 15:30, so 7.2 and 7.4 m must leave by 15:30.
'use strict';
const fs = require('fs'), path = require('path'), vm = require('vm');

const html = fs.readFileSync(path.join(__dirname, '..', '..', 'main', 'new_one3.html'), 'utf8');
const between = (from, to) => { const a = html.indexOf(from), b = html.indexOf(to); if (a < 0 || b < a) throw new Error('marker not found: ' + from); return html.slice(a, b); };
const code = between('// Departure limits written by the pitch engine', '// The TIMED length rules')
           + html.slice(html.indexOf('let timedRulesCache'), html.indexOf('function isTimeAllowed'))     // timedLengthRulesFor(), with its cache
           + between('function parseDateFromInput', 'function showLengthRestrictionModal');

const ctx = {
  departureLimits: [], chosen: [], currentLang: 'en', lengthRestrictions: [], globalAvailability: { start: '08:30', end: '19:15' }, Math, Date, Array, Set, String, isNaN, parseFloat,
  translations: { en: { lengthRestriction: { title: 'Pitch not available', departureLimitMessage: 'Leave {lengths} on {date} by {latest} ({latest}!)' } } },
};
vm.createContext(ctx);
vm.runInContext(code + '\nfunction selectedVehicleLengths() { return chosen; }', ctx);
const findFn = vm.runInContext('findDepartureLimit', ctx);
// A stay as the real form holds it: the departure field is a DATE only (midnight); the guest leaves at the time of day he arrived.
const find = (stay) => findFn(stay && stay.arrival, stay && stay.departure);
const message = vm.runInContext('departureLimitMessage', ctx);

const limits = [
  { date: '06/12/2026', length: '7.2', latest: '15:30' },
  { date: '06/12/2026', length: '7.4', latest: '15:30' },
  { date: '07/12/2026', length: '7.4', latest: '12:00' },
];
let failures = 0;
function check(label, actual, expected) {
  const ok = JSON.stringify(actual) === JSON.stringify(expected);
  if (!ok) failures++;
  console.log((ok ? 'PASS  ' : 'FAIL  ') + label + (ok ? '' : `  (expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)})`));
}
const leave = (d, h, m) => ({ arrival: new Date(2026, 11, d - 1, h, m), departure: new Date(2026, 11, d) });   // leaves on the d-th at h:m (arrived the day before at h:m); December 2026

ctx.departureLimits = limits;
ctx.chosen = [7.4];
check('leaves at 15:31, one minute late: refused', find(leave(6, 15, 31)), { date: '06/12/2026', latest: '15:30', lengths: '7.4 m' });
check('leaves exactly at 15:30, when the next guest arrives: accepted', find(leave(6, 15, 30)), null);
check('leaves at 08:30, long before: accepted', find(leave(6, 8, 30)), null);
check('leaves at 17:00 on the 6th: refused', find(leave(6, 17, 0)) !== null, true);
check('another date without a limit: accepted', find(leave(8, 17, 0)), null);
check('the 7th has its own limit (12:00): 12:15 is refused', find(leave(7, 12, 15)), { date: '07/12/2026', latest: '12:00', lengths: '7.4 m' });

ctx.chosen = [5.0];
check('another length is not limited', find(leave(6, 17, 0)), null);
ctx.chosen = [7.0, 7.4];
check('a group: one vehicle of the limited length is enough to refuse', find(leave(6, 17, 0)) !== null, true);
ctx.chosen = [7.2, 7.4];
check('two limited lengths on the same day are both named, the limit is not repeated', find(leave(6, 16, 0)), { date: '06/12/2026', latest: '15:30', lengths: '7.2 m, 7.4 m' });
ctx.chosen = [7.4, 7.4];
check('two vehicles of the same length are named once', find(leave(6, 16, 0)).lengths, '7.4 m');

ctx.chosen = [7.4];
ctx.departureLimits = [];
check('no limits written (older engine, or nothing scarce): accepted', find(leave(6, 17, 0)), null);
ctx.departureLimits = null;
check('limits missing altogether: accepted', find(leave(6, 17, 0)), null);
ctx.departureLimits = limits;
check('no departure chosen yet: nothing to check', find(null), null);
check('an invalid date: nothing to check', find({ arrival: new Date('nope'), departure: new Date(2026, 11, 6) }), null);
check('the departure field has no time (midnight): the ARRIVAL\'s time of day decides, not the 00:00 of the field', [find(leave(6, 17, 0)) !== null, find(leave(6, 14, 30))], [true, null]);
check('a stay of three nights is judged on the date it ends: arrive 04/12 17:00, leave 07/12 -> the 7th has a 12:00 limit, so refused',
  find({ arrival: new Date(2026, 11, 4, 17, 0), departure: new Date(2026, 11, 7) }) !== null, true);
check('...and the same stay leaving on a date without a limit is accepted', find({ arrival: new Date(2026, 11, 4, 17, 0), departure: new Date(2026, 11, 9) }), null);

// ── The arrival hour grid: a NIGHT window must not empty it ──
// The engine refuses the stays that SLEEP a blocked night with a timed rule that starts after reception closes (19:16-23:59), so a guest who only
// leaves that day is accepted. The form hides the arrival slots that a timed rule refuses, and every slot of the day would be refused for that
// rule: the guest would see an empty list of hours and could not confirm. A rule that starts after reception closes is left to the popup instead.
const timedRaw = vm.runInContext('timedLengthRulesFor', ctx);
// The form caches the answer per day, lengths and NUMBER of rules (the rules load once in production); reset it between cases here.
const timedFor = (d) => { vm.runInContext('timedRulesCache = { key: null, rules: [] }', ctx); return timedRaw(d); };
const day = new Date(2030, 6, 5);
const night = { startDate: '05/07/2030', endDate: '05/07/2030', length: '7.8', startTime: '19:16', endTime: '23:59' };
const hours = { startDate: '05/07/2030', endDate: '05/07/2030', length: '7.8', startTime: '08:30', endTime: '13:00' };
ctx.chosen = [7.8];
ctx.lengthRestrictions = [night];
check('a night window (19:16-23:59) hides no arrival slot', timedFor(day).length, 0);
ctx.lengthRestrictions = [hours];
check('an arrival-hours window (08:30-13:00) still hides its slots', timedFor(day).length, 1);
ctx.lengthRestrictions = [night, hours];
check('both on the same day: only the arrival-hours window counts', timedFor(day).map(r => r.startTime), ['08:30']);
ctx.globalAvailability = { start: '08:30', end: '19:30' };
ctx.lengthRestrictions = [{ ...night, startTime: '19:31' }];
check('it follows the reception closing time (19:30 -> a window from 19:31 is a night window)', timedFor(day).length, 0);
ctx.lengthRestrictions = [{ ...hours, startTime: '19:15', endTime: '19:30' }];
check('a window that starts before reception closes is an arrival window, even if it ends after', timedFor(day).length, 1);

// ── Wiring: editing the ARRIVAL while a departure is set must run the stay checks again ──
// The departure limit depends on the arrival's time of day, so arriving 10:00 -> leaving on the 2nd (accepted) and then changing the arrival to 16:00
// while keeping the 2nd must be refused at once, not only at the submit button. hideDatePicker() reads the DOM, so it cannot run here; this only
// guards the call itself (the behaviour was checked in the real form: arrival 10:00, departure the 2nd, arrival edited to 16:00 -> the popup).
const picker = between('function hideDatePicker', 'function runDepartureChecks');
const arrivalBranch = picker.slice(0, picker.indexOf('DEPARTURE CHECK'));
const departureBranch = picker.slice(picker.indexOf('DEPARTURE CHECK'));
check('hideDatePicker: confirming the arrival re-runs the stay checks when a departure is already set', /parseDateFromInput\(document\.getElementById\("departureDateTime"\)\.value\)[\s\S]*runDepartureChecks\(arrival, keptDeparture\)/.test(arrivalBranch), true);
check('hideDatePicker: confirming the departure runs them too', departureBranch.includes('runDepartureChecks(arrival, departure)'), true);
const checks = between('function runDepartureChecks', 'function changeMonth');
check('runDepartureChecks judges the departure limit and clears the departure when it refuses', [checks.includes('findDepartureLimit(arrival, departure)'), checks.includes('return false;')], [true, true]);

const text = message({ date: '06/12/2026', latest: '15:30', lengths: '7.4 m' });
check('the message fills every placeholder, each one wherever it appears', text.message, 'Leave 7.4 m on 06/12/2026 by 15:30 (15:30!)');
check('the message carries the shared title and is marked invalid', [text.valid, text.title], [false, 'Pitch not available']);
ctx.currentLang = 'xx';
check('an unknown language falls back to English', message({ date: 'd', latest: 'l', lengths: 'x' }).message, 'Leave x on d by l (l!)');

console.log(failures === 0 ? '\nAll tests passed.' : `\n${failures} test(s) failed.`);
process.exit(failures === 0 ? 0 : 1);
