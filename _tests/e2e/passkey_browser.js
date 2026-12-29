/*
 * Passkeys in a real browser, with a virtual authenticator standing in for the
 * device. Run by passkey_e2e.py, which starts the server, makes the account and
 * sets the environment.
 */
'use strict';
const fs = require('fs');
const { execFileSync } = require('child_process');
const { chromium } = require('playwright');
const { BASE, EMAIL, PASSWORD, ACCOUNT, BOOTSTRAP_DIR } = process.env;

let failed = 0;
const check = (name, ok, info = '') => {
    if (!ok) failed++;
    console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok ? '' : ' ' + String(info).slice(0, 300)));
};
// Changes the account from outside, as an administrator would
const account = (what) => execFileSync(ACCOUNT.split(' ')[0], [...ACCOUNT.split(' ').slice(1), what]).toString().trim();

(async () => {
    const browser = await chromium.launch({ args: ['--no-proxy-server'] });
    const context = await browser.newContext();
    // The styling and script files from other sites: a local copy of Bootstrap if
    // there is one (the pop-up windows need it), otherwise nothing
    await context.route((url) => url.hostname !== 'localhost', (route) => {
        const file = BOOTSTRAP_DIR && route.request().url().match(/bootstrap@[\d.]+\/dist\/(.+)$/);
        return file ? route.fulfill({ path: `${BOOTSTRAP_DIR}/${file[1]}`,
            headers: { 'Access-Control-Allow-Origin': '*' } }) : route.abort();
    });
    const page = await context.newPage();
    page.setDefaultTimeout(20000);

    const cdp = await context.newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    const { authenticatorId } = await cdp.send('WebAuthn.addVirtualAuthenticator', { options: {
        protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true,
        isUserVerified: true, automaticPresenceSimulation: true } });

    const message = () => page.locator('#statusMessage').innerText();
    const settled = async (pattern) => {
        await page.waitForFunction((p) => new RegExp(p).test(
            (document.getElementById('statusMessage') || {}).textContent || ''), pattern).catch(() => {});
        return message().catch(() => page.url());
    };

    const passwordSignIn = async () => {
        account('clear-limits');
        await page.goto(BASE + '/login');
        await page.locator('#identifier').fill(EMAIL);
        await page.locator('#password').fill(PASSWORD);
        await page.waitForTimeout(4000); // the form refuses anything faster than a person
        await page.locator('#loginForm [type=submit]').click();
        await page.waitForURL((u) => !u.pathname.startsWith('/login')).catch(async (e) => {
            throw new Error('password sign-in: ' + (await page.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 300));
        });
    };

    // Register. Signed in a while ago: asked to sign in again first
    await passwordSignIn();
    account('signed-in-long-ago');
    await page.goto(BASE + '/auth/passkey-register');
    check('adding one asks for a fresh sign-in', page.url().includes('/login?reauth=1'), page.url());
    account('clear-limits');
    await page.locator('#identifier').fill(EMAIL);
    await page.locator('#password').fill(PASSWORD);
    await page.waitForTimeout(4000);
    await page.locator('#loginForm [type=submit]').click();
    await page.waitForURL('**/auth/passkey-register');
    await page.locator('#deviceName').fill('Test device');
    await page.locator('#registerButton').click();
    let said = await settled('successfully|Failed');
    check('a passkey can be added', /created successfully/.test(said), said);
    await page.waitForURL('**/settings/security').catch(() => {});

    const held = (await cdp.send('WebAuthn.getCredentials', { authenticatorId })).credentials;
    check('it is stored on the device', held.length === 1 && held[0].isResidentCredential, JSON.stringify(held));

    await page.goto(BASE + '/settings/passkeys');
    check('it is listed', await page.getByText('Test device').first().isVisible());

    // Sign in with it: from the sign-in page, no address typed
    const passkeySignIn = async () => {
        await context.clearCookies();
        await page.goto(BASE + '/login');
        await page.getByRole('link', { name: 'Sign in with a passkey' }).click();
        await page.locator('#loginButton').click();
        return settled('successful|failed|required|MFA');
    };
    // Asked by the page itself: any other client has another fingerprint
    const signedIn = async () => page.evaluate(async () => (await fetch('/__session')).json());

    said = await passkeySignIn();
    check('it signs in', /successful/.test(said), said);
    await page.waitForURL('**/dashboard').catch(() => {});
    check('and lands on the dashboard', page.url().endsWith('/dashboard') && (await signedIn()).user_id > 0, page.url());

    account('signed-in-long-ago');
    await page.goto(BASE + '/auth/passkey-register');
    await page.getByRole('link', { name: 'Sign in with a passkey' }).click();
    await page.locator('#loginButton').click();
    await page.waitForURL('**/auth/passkey-register').catch(() => {});
    check('a passkey also serves to sign in again', page.url().endsWith('/auth/passkey-register'), page.url());

    // Every gate still applies
    account('suspend');
    said = await passkeySignIn();
    check('a suspended account is refused', /suspended/.test(said) && !(await signedIn()).user_id, said);
    account('restore');

    account('mfa');
    said = await passkeySignIn();
    await page.waitForURL('**/mfa/verify').catch(() => {});
    check('two-step verification is still asked', page.url().endsWith('/mfa/verify') && !(await signedIn()).user_id, page.url());
    account('no-mfa');

    account('unconfirmed');
    await passkeySignIn();
    await page.waitForURL('**/verify-required**').catch(() => {});
    check('an unconfirmed address is still held', page.url().includes('/verify-required'), page.url());
    account('confirmed');

    await cdp.send('WebAuthn.setUserVerified', { authenticatorId, isUserVerified: false });
    said = await passkeySignIn();
    check('the device must check the person', /failed/i.test(said) && !(await signedIn()).user_id, said);
    await cdp.send('WebAuthn.setUserVerified', { authenticatorId, isUserVerified: true });

    // Remove it
    await context.clearCookies();
    await passwordSignIn();
    await page.goto(BASE + '/settings/passkeys');
    await page.getByRole('button', { name: /Remove/ }).first().click();
    await page.locator('.modal.show').getByRole('button', { name: 'Remove PassKey' }).click();
    check('it can be removed', await page.getByText('PassKey removed successfully').isVisible());
    said = await passkeySignIn();
    check('and then no longer signs in', /not found|inactive/.test(said) && !(await signedIn()).user_id, said);

    await browser.close();
    process.exit(failed ? 1 : 0);
})().catch((error) => { console.log('FAIL ' + error.message.slice(0, 600)); process.exit(1); });
