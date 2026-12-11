/**
 * run.js -- pricing test runner (front end vs back end)
 *
 * GREEN LIGHT: the current code must pass every check.
 * RED LIGHT:   for each "mutant" we copy the project, break ONE thing on purpose,
 *              and re-run the same checks. The suite must FAIL. If it passes,
 *              the test is blind to that kind of bug and is not trustworthy.
 *
 * Usage: node run.js
 */
const fs = require('fs'), path = require('path'), os = require('os');
const { execFileSync, spawn } = require('child_process');

const MAIN = path.resolve(__dirname, '../../main');

// Independent "spec": the business rule written down once, in plain numbers.
// 20 EUR/24h flat; +0 / +5 / +10 EUR/24h for 4A / 7A / 10A; +5 EUR/24h car/trailer.
const SPEC = { base: 20, car: 5, amps: { 4: 0, 7: 5, 10: 10 } };
const spec = (n, amps, car) => SPEC.base * n + SPEC.amps[amps] * n + (car === 'Y' ? SPEC.car * n : 0);
const eq = (a, b) => Math.abs(a - b) < 0.005;

async function runSuite(root, port) {
  const failures = [];
  const server = spawn('php', ['-S', `localhost:${port}`, '-t', root], { stdio: 'ignore' });
  await new Promise(r => setTimeout(r, 800));
  try {
    const back = JSON.parse(execFileSync('php', [path.join(__dirname, 'backend_prices.php'), path.join(root, 'form_to_db.php')]).toString());
    const front = JSON.parse(execFileSync('node', [path.join(__dirname, 'frontend_prices.js'), `http://localhost:${port}`]).toString());

    const feesSrc = fs.readFileSync(path.join(root, 'fees.php'), 'utf8');
    const feeCents = Number(/ONLINE_RESERVATION_FEE_CENTS\s*=\s*(\d+)/.exec(feesSrc)[1]);
    const fee = feeCents / 100;

    // Check 1: fee constant identical on both sides.
    if (!eq(front.multi.feeConst, fee)) failures.push(`fee mismatch: html=${front.multi.feeConst} fees.php=${fee}`);

    // Check 2: every scenario, front vs back vs spec.
    front.rows.forEach(f => {
      const b = back.find(x => x.nights === f.nights && x.amps === f.amps && x.car === f.car);
      const tag = `${f.nights}d ${f.amps}A car=${f.car}`;
      const s = spec(f.nights, f.amps, f.car);
      if (!eq(f.perVehicle, b.amount)) failures.push(`[${tag}] front per-vehicle ${f.perVehicle} != back ${b.amount}`);
      if (!eq(f.shown, b.amount + fee))  failures.push(`[${tag}] screen total ${f.shown} != back+fee ${b.amount + fee}`);
      if (!eq(b.amount, s))              failures.push(`[${tag}] back ${b.amount} != spec ${s}`);
      if (!eq(f.perVehicle, s))          failures.push(`[${tag}] front ${f.perVehicle} != spec ${s}`);
    });

    // Check 3: multi-vehicle total = sum of per-vehicle amounts + fee, and equals spec.
    const m = front.multi;
    const specSum = m.plan.reduce((t, [a, c]) => t + spec(m.nights, a, c ? 'Y' : 'N'), 0);
    const sumFront = m.amounts.reduce((t, x) => t + x, 0);
    if (!eq(m.shown, sumFront + fee)) failures.push(`multi: screen ${m.shown} != sum(per-vehicle) ${sumFront} + fee ${fee}`);
    if (!eq(sumFront, specSum))       failures.push(`multi: front sum ${sumFront} != spec ${specSum}`);

    return { failures, checked: front.rows.length };
  } finally { server.kill(); }
}

function mutate(root, file, from, to) {
  const p = path.join(root, file);
  const s = fs.readFileSync(p, 'utf8');
  if (s.split(from).length !== 2) throw new Error(`mutation anchor not unique in ${file}: ${from}`);
  fs.writeFileSync(p, s.replace(from, to));
}

const MUTANTS = [
  ['front only: 7A option value 5 -> 6',        r => mutate(r, 'new_one3.html', 'value="5" data-amount="7"', 'value="6" data-amount="7"')],
  ['back only: 7A surcharge 5 -> 6',            r => mutate(r, 'form_to_db.php', '7  => 5.0', '7  => 6.0')],
  ['front only: car rate 5 -> 10',              r => mutate(r, 'new_one3.html', 'CAR_RATE_PER_DAY  = 5', 'CAR_RATE_PER_DAY  = 10')],
  ['back only: base rate 20 -> 18',             r => mutate(r, 'form_to_db.php', 'BASE_RATE_PER_DAY = 20', 'BASE_RATE_PER_DAY = 18')],
  ['fee drift: fees.php 50c -> 100c',           r => mutate(r, 'fees.php', 'ONLINE_RESERVATION_FEE_CENTS = 50', 'ONLINE_RESERVATION_FEE_CENTS = 100')],
  ['both sides stale: 10A surcharge 10 -> 12',  r => { mutate(r, 'form_to_db.php', '10 => 10.0', '10 => 12.0'); mutate(r, 'new_one3.html', 'value="10" data-amount="10"', 'value="12" data-amount="10"'); }],
];

(async () => {
  let port = 8100, bad = 0;
  const copy = () => { const d = fs.mkdtempSync(path.join(os.tmpdir(), 'price-')); fs.cpSync(MAIN, d, { recursive: true }); return d; };

  console.log('GREEN LIGHT  (current code, must pass)');
  const g = await runSuite(MAIN, port++);
  console.log(g.failures.length ? `  FAIL  ${g.failures.length} problem(s)` : `  PASS  ${g.checked} scenarios + multi-vehicle + fee sync`);
  g.failures.slice(0, 10).forEach(f => console.log('        ' + f));
  if (g.failures.length) bad++;

  console.log('\nRED LIGHT  (deliberately broken copy, suite must FAIL)');
  for (const [name, fn] of MUTANTS) {
    const d = copy(); fn(d);
    const r = await runSuite(d, port++);
    const caught = r.failures.length > 0;
    console.log(`  ${caught ? 'CAUGHT ' : 'MISSED '} ${name}${caught ? `  (${r.failures.length} failing checks)` : ''}`);
    if (!caught) bad++;
    fs.rmSync(d, { recursive: true, force: true });
  }
  console.log(bad ? `\nRESULT: ${bad} problem(s)` : '\nRESULT: all green, all mutants caught');
  process.exit(bad ? 1 : 0);
})();
