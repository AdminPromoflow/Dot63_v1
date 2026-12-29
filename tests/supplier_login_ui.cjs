const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../view/log_inSupplier/log_inSupplier/loginSupplier.js'), 'utf8');

function loginPage(fetch) {
  const fields = {};
  const document = {
    querySelector: () => null,
    getElementById: id => fields[id] ??= {
      disabled: false, value: '', textContent: '', validity: { valid: true }, addEventListener() {}, focus() {}
    }
  };
  const window = { location: { href: 'login' } };
  const login = vm.runInNewContext(source + '\nclassLogin', { document, window, fetch, FormData, Headers, TypeError });
  fields.email.value = 'supplier@example.test';
  fields.password.value = 'Test password';
  return { fields, window, submit: () => login.loginSupplier() };
}

test('a rejected supplier login explains the error and allows a successful retry', async () => {
  const responses = [
    Response.json({ response: false, error: 'Invalid credentials' }, { status: 401 }),
    Response.json({ response: true })
  ];
  const { fields, window, submit } = loginPage(() => responses.shift());
  await submit();
  assert.match(fields['pass-help'].textContent, /email or password/i);
  assert.equal(fields.login_enter.disabled, false);
  assert.equal(window.location.href, 'login');
  await submit();
  assert.equal(fields['pass-help'].textContent, '');
  assert.match(window.location.href, /dashboard_supplier\/index\.php$/);
});

test('service errors and malformed responses are distinct from a failed connection', async () => {
  for (const [fetch, expected] of [
    [() => Response.json({ response: false }, { status: 503 }), /unavailable/i],
    [() => new Response('<html>Unexpected response</html>'), /unavailable/i],
    [() => { throw new TypeError('Failed to fetch'); }, /connection/i]
  ]) {
    const { fields, window, submit } = loginPage(fetch);
    await submit();
    assert.match(fields['pass-help'].textContent, expected);
    assert.equal(fields.login_enter.disabled, false);
    assert.equal(window.location.href, 'login');
  }
});
