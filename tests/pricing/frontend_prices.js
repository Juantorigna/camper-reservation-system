/**
 * frontend_prices.js  --  "what does the BROWSER charge?"
 *
 * Opens the real new_one3.html in headless Chromium, fills in the same
 * scenarios as backend_prices.php, and reads what the page itself computes:
 *   - calculateTotalCharge()      -> number shown to the customer (#totalCharge)
 *   - getVehicleAmountsFromIds()  -> per-vehicle amounts sent to Stripe
 *
 * Electricity is chosen by the <option>'s data-amount (the amps), exactly like
 * a user clicking the dropdown. The page then uses the option's VALUE as the
 * surcharge per day. That value-vs-amps pairing is a classic place for the
 * front and back ends to drift apart, so we test it explicitly.
 *
 * Usage: node frontend_prices.js <base-url>   e.g. http://localhost:8099
 */
const { chromium } = require('playwright');

(async () => {
  const base = process.argv[2];
  const browser = await chromium.launch();
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(String(e)));
  await page.goto(`${base}/new_one3.html`, { waitUntil: 'domcontentloaded' });

  const rows = await page.evaluate(async () => {
    const sleep = ms => new Promise(r => setTimeout(r, ms));
    const pad = n => String(n).padStart(2, '0');
    const fmt = d => `${pad(d.getDate())}/${pad(d.getMonth()+1)}/${d.getFullYear()} 12:00`;
    const out = [];

    for (let n = 1; n <= 9; n++) {
      for (const amps of [4, 7, 10]) {
        for (const car of ['N', 'Y']) {
          // 1 vehicle, same dates as the backend script (10 Dec 2026 + n days)
          const arr = new Date(2026, 11, 10), dep = new Date(2026, 11, 10 + n);
          document.getElementById('arrivalDateTime').value = fmt(arr);
          document.getElementById('departureDateTime').value = fmt(dep);

          const vc = document.getElementById('vehicleCount');
          vc.value = '1';
          vc.dispatchEvent(new Event('change', { bubbles: true }));
          await sleep(120);                       // page builds fields (setTimeout inside)

          const sel = document.getElementById('vehicleElectricity1');
          const opt = [...sel.options].find(o => o.dataset.amount === String(amps));
          sel.value = opt.value;
          sel.dispatchEvent(new Event('change', { bubbles: true }));
          document.getElementById('HasCarCheck1').checked = (car === 'Y');

          calculateTotalCharge();
          const shown = parseFloat(document.getElementById('totalCharge').value.replace(/[^\d.]/g, ''));
          window.STRIPE_RESERVATION_IDS = ['TEST1'];
          const perVehicle = getVehicleAmountsFromIds()[0].amount;
          out.push({ nights: n, amps, car, shown, perVehicle, feeConst: ONLINE_RESERVATION_FEE });
        }
      }
    }

    // Multi-vehicle scenario: 3 nights, 3 vehicles with different options.
    // Checks that the on-screen total equals the sum of per-vehicle amounts + fee.
    document.getElementById('arrivalDateTime').value = fmt(new Date(2026, 11, 10));
    document.getElementById('departureDateTime').value = fmt(new Date(2026, 11, 13));
    const vc = document.getElementById('vehicleCount');
    vc.value = '3';
    vc.dispatchEvent(new Event('change', { bubbles: true }));
    await sleep(200);
    const plan = [[7, true], [10, false], [4, true]];
    plan.forEach(([amps, car], i) => {
      const sel = document.getElementById(`vehicleElectricity${i+1}`);
      sel.value = [...sel.options].find(o => o.dataset.amount === String(amps)).value;
      document.getElementById(`HasCarCheck${i+1}`).checked = car;
    });
    calculateTotalCharge();
    const multiShown = parseFloat(document.getElementById('totalCharge').value.replace(/[^\d.]/g, ''));
    window.STRIPE_RESERVATION_IDS = ['A', 'B', 'C'];
    const multiAmounts = getVehicleAmountsFromIds().map(x => x.amount);
    return { rows: out, multi: { plan, nights: 3, shown: multiShown, amounts: multiAmounts, feeConst: ONLINE_RESERVATION_FEE } };
  });

  await browser.close();
  if (errors.length) console.error('PAGE ERRORS:', errors.join('\n'));
  console.log(JSON.stringify(rows));
})();
