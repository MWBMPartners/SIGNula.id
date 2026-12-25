/*
 * The example app in a real browser. Run by client_library_e2e.py, which starts
 * the servers and sets the environment.
 *
 * The Python test writes its own "Origin" header, so it cannot see what a
 * browser really sends from these pages. This one presses the buttons.
 */
'use strict';
const { chromium } = require('playwright');
const { APP, ID, EMAIL, PASSWORD, LOCAL_PASSWORD } = process.env;

(async () => {
    const browser = await chromium.launch({
        // Both made-up names are this machine
        args: ['--host-resolver-rules=MAP rp.test.example 127.0.0.1, MAP id.test.example 127.0.0.1', '--no-proxy-server'],
    });
    const page = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
    page.setDefaultTimeout(30000);
    const refused = [];
    page.on('response', (r) => { if (r.status() === 403) refused.push(r.url()); });

    const see = async (text) => {
        try {
            await page.getByText(text).first().waitFor();
        } catch (error) {
            throw new Error(`no "${text}" at ${page.url().split('?')[0]} (403s: ${refused.length}): `
                + (await page.locator('body').innerText()).slice(0, 300));
        }
    };
    const press = (name) => page.getByRole('button', { name, exact: true }).click();

    // Local sign-in
    await page.goto(APP + '/index.php');
    await page.getByLabel('User name').fill('chrome');
    await page.getByLabel('Password').fill(LOCAL_PASSWORD);
    await press('Sign in');
    await see('Signed in as chrome');

    // Connect: password, SIGNula sign-in, confirm
    await page.getByRole('link', { name: 'Connect SIGNula.id' }).click();
    await page.getByLabel('Your password here').fill(LOCAL_PASSWORD);
    await press('Continue to SIGNula.id');
    await page.waitForURL((url) => url.href.startsWith(ID + '/login'));
    await page.locator('input[name="identifier"]').fill(EMAIL);
    await page.locator('input[name="password"]').fill(PASSWORD);
    await page.waitForTimeout(3500); // SIGNula refuses a sign-in posted instantly
    await page.locator('input[name="password"]').press('Enter');
    await see('Connect this SIGNula.id?');
    await see(EMAIL);
    await press('Connect');
    await see('Signed in with SIGNula.id');

    // Sign out of the app only, then in again with SIGNula
    await press('Sign out');
    await page.getByRole('link', { name: 'Sign in with SIGNula.id' }).click();
    await see('Signed in as chrome');

    // Sign out everywhere
    await page.getByLabel('Also sign out of SIGNula.id').check();
    await press('Sign out');
    await page.waitForURL(APP + '/index.php');
    await page.getByRole('link', { name: 'Sign in with SIGNula.id' }).waitFor();
    await page.getByRole('link', { name: 'Sign in with SIGNula.id' }).click();
    await page.waitForURL((url) => url.href.startsWith(ID + '/login'));

    await browser.close();
})().catch((error) => { console.log(error.message); process.exit(1); });
