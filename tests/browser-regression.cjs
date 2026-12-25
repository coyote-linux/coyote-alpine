// Optional browser pass on the isolated ISO guest owned by qemu-regression.py.
const assert = require('node:assert/strict');
const { createHash, X509Certificate } = require('node:crypto');
const { readFileSync } = require('node:fs');
const { chromium } = require('playwright-core');

async function checkNavigation(page, width, height) {
    await page.setViewportSize({ width, height });
    const links = await page.locator('nav a').evaluateAll(items =>
        items.map(a => [a.pathname, a.innerText.trim()]));
    assert.ok(links.length >= 11, 'Incomplete sidebar');
    for (const [path, label] of links) {
        if (width <= 768) {
            await page.getByRole('button', { name: 'Toggle Navigation' }).click();
        }
        await page.locator('nav a[href="' + path + '"]').click();
        await page.waitForURL('**' + path);
        const expected = path === '/dhcp' ? 'DHCP Server' : label;
        assert.equal(await page.title(), expected, path);
        assert.equal(await page.locator('h1').innerText(), expected, path);
        assert.equal(await page.locator('nav a.active').getAttribute('href'), path);
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width, path);
        if (path === '/network' && width === 390) {
            const edit = page.locator('a[href="/network/interface/eth0"]');
            await edit.scrollIntoViewIfNeeded();
            const box = await edit.boundingBox();
            assert.ok(box.x >= 0 && box.x + box.width <= width, 'Edit action offscreen');
            assert.equal(await page.evaluate(() => window.scrollX), 0, 'Table moved the entire page');
        }
    }
}

async function checkPatterns(page) {
    const forms = ['/system', '/firewall/acl/new'];
    if (await page.locator('nav a[href="/loadbalancer"]').count()) {
        forms.push('/loadbalancer/frontend/new', '/loadbalancer/backend/new');
    }
    if (await page.locator('nav a[href="/vpn"]').count()) {
        await page.goto('/vpn');
        for (const protocol of ['ipsec', 'openvpn', 'wireguard']) {
            const path = '/vpn/' + protocol;
            if (await page.locator('main a[href="' + path + '"]').count()) {
                forms.push(path + '/new');
            }
        }
    }
    for (const path of forms) {
        await page.goto(path);
        const input = page.locator('input[pattern]');
        await input.fill(path === '/system' ? 'qa-' : '9bad');
        assert.ok(await input.evaluate(i => i.validity.patternMismatch), path + ' accepted invalid name');
        await input.fill(path === '/system' ? 'qa-1' : 'qa-1_test');
        assert.ok(await input.evaluate(i => i.checkValidity()), path + ' rejected valid name');
    }
}

async function checkServiceEditors(page) {
    // Never contact an external CA. The isolated ACME suite handles issuance.
    await page.goto('/certificates');
    await page.fill('#acme_domain', 'router.test');
    assert.equal(await page.locator('#acme input[name="agree"]').evaluate(i => i.validity.valueMissing), true);
    assert.equal(await page.locator('#acme button[value="issue"]').count(), 0);
    await page.goto('/network/bridge');
    assert.equal(await page.title(), 'Add Bridge');
    assert.equal(await page.locator('input[name="members[]"][value="eth0"]').count(), 0);

    // Keep browser edits in the draft. The three-VM suite tests the live rules.
    await page.goto('/system');
    await page.selectOption('#syslog_remote_protocol', 'tcp');
    await page.fill('#syslog_remote_host', '192.0.2.53');
    await page.check('input[name="syslog_remote_enabled"]');
    await page.locator('form[action="/system/syslog"] button').click();
    await page.locator('.alert-success').waitFor();
    assert.equal(await page.inputValue('#syslog_remote_protocol'), 'tcp');
    await page.goto('/dns');
    await page.selectOption('#enabled', '1');
    await page.fill('#forwarders', '192.0.2.53, 2001:db8::53');
    await page.getByRole('button', { name: 'Save DNS Forwarding' }).click();
    await page.getByText('Select at least one trusted interface', { exact: false }).waitFor();
    await page.selectOption('#enabled', '1');
    await page.check('input[name="interfaces[]"][value="eth0"]');
    await page.fill('#forwarders', '192.0.2.53, 2001:db8::53');
    await page.getByRole('button', { name: 'Save DNS Forwarding' }).click();
    await page.locator('.alert-success').waitFor();
    assert.equal(await page.inputValue('#forwarders'), '192.0.2.53\n2001:db8::53');
    assert.ok(await page.isChecked('input[name="interfaces[]"][value="eth0"]'));

    await page.goto('/firewall');
    await page.getByRole('link', { name: 'Router Service Access' }).click();
    assert.equal(await page.title(), 'Router Service Access');
    assert.equal(await page.locator('nav a.active').getAttribute('href'), '/firewall');
    await page.selectOption('#interface', 'eth0');
    await page.fill('#source', '192.0.2.0/24');
    await page.fill('#destination', '10.0.2.15');
    await page.selectOption('#protocol', 'udp');
    await page.fill('#destination_port', '1194');
    await page.getByRole('button', { name: 'Add Permission' }).click();
    await page.getByText('UDP/1194').waitFor();
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), page.viewportSize().width);
    await page.getByRole('link', { name: 'Edit', exact: true }).click();
    assert.equal(await page.inputValue('#protocol'), 'udp');
    await page.fill('#source', '192.0.2.2');
    await page.getByRole('button', { name: 'Save Permission' }).click();
    await page.getByRole('cell', { name: '192.0.2.2', exact: true }).waitFor();
    await page.getByRole('button', { name: 'Delete' }).click();
    await page.getByText('No router service permissions', { exact: false }).waitFor();
    await page.goto('/apply');
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Discard Changes' }).click();
    await page.getByText('No configuration changes pending.', { exact: true }).waitFor();
    await page.goto('/dns');
    assert.equal(await page.inputValue('#enabled'), '0');
    console.log('PASS Chromium DNS and router service forms, mobile layout and draft discard');
}

async function main() {
    const [baseURL, password, certificate] = JSON.parse(readFileSync(0, 'utf8'));
    const host = new URL(baseURL);
    assert.equal(host.protocol, 'https:');
    assert.equal(host.hostname, '127.0.0.1');
    // Accept just this guest's self-signed key in a disposable browser profile.
    const key = new X509Certificate(certificate).publicKey.export({ type: 'spki', format: 'der' });
    const pin = createHash('sha256').update(key).digest('base64');
    const browser = await chromium.launch({
        executablePath: process.env.COYOTE_TEST_BROWSER,
        chromiumSandbox: true,
        args: ['--no-proxy-server', '--ignore-certificate-errors-spki-list=' + pin],
    });
    try {
        const page = await browser.newPage({ baseURL });
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        page.on('console', msg => {
            if (msg.type() === 'error') errors.push(msg.text());
        });
        await page.goto('/login');
        await page.fill('input[name="username"]', 'admin');
        await page.fill('input[name="password"]', password);
        await page.getByRole('button', { name: 'Log In' }).click();
        await page.waitForURL('**/dashboard');
        await checkNavigation(page, 1280, 800);
        await checkNavigation(page, 390, 844);
        await checkServiceEditors(page);
        await checkPatterns(page);
        assert.deepEqual(errors, []);
        console.log('PASS Chromium navigation, page titles, mobile layout and native form validation');
    } finally {
        await browser.close();
    }
}

main().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
