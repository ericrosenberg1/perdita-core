// Run: node --test tests/analytics-consent.test.mjs
// (tests/smoke.php runs it too when node is on PATH.)
//
// The Analytics module's head bootstrap decides whether a page_view counts.
// Before 0.19.3-alpha it applied a stored Accept after gtag('config'), and
// config sends the page_view, so every page_view went out denied, even for
// visitors who had accepted, and GA4 dropped them. Since 0.19.6-beta the
// stored choice goes into the consent default itself, the pattern Nonprofit
// Manager's site uses, so nothing sits between the default and config. These
// tests execute the shipped scripts and pin the order plus the consent rules:
// opt-in and opt-out defaults, privacy signals, the Simple Consent Manager
// cookie migration, consent-only operation, and the banner's controls.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const ASSETS = new URL('../inc/modules/analytics/assets/', import.meta.url);
const BOOTSTRAP = readFileSync(new URL('consent-bootstrap.js', ASSETS), 'utf8');
const BANNER = readFileSync(new URL('banner.js', ASSETS), 'utf8');

function page({
  cookie = '',
  dnt = null,
  gpc = undefined,
  id = 'G-TEST123',
  respectDnt = true,
  model = 'opt_in',
  adSignals = false,
  scmBanner = false,
} = {}) {
  const attrs = {};
  const window = { perditaAnalytics: { id, model, adSignals, respectDnt, scmBanner }, location: { protocol: 'https:' } };
  window.navigator = { doNotTrack: dnt, globalPrivacyControl: gpc };
  // A cookie jar that behaves like document.cookie: reads return every
  // name=value pair, writes set one.
  const jar = new Map(
    cookie
      .split(';')
      .map((c) => c.trim())
      .filter(Boolean)
      .map((c) => [c.slice(0, c.indexOf('=')), c.slice(c.indexOf('=') + 1)]),
  );
  const writes = [];
  // Script elements the bootstrap adds to the head (Google's loader).
  const loaded = [];
  const document = {
    createElement: (tag) => ({ tag }),
    head: { appendChild: (node) => loaded.push(node.src) },
    get cookie() {
      return [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
    },
    set cookie(v) {
      writes.push(v);
      const pair = v.split(';')[0];
      jar.set(pair.slice(0, pair.indexOf('=')), pair.slice(pair.indexOf('=') + 1));
    },
    readyState: 'complete',
    documentElement: {
      setAttribute: (k, v) => (attrs[k] = v),
      getAttribute: (k) => (k in attrs ? attrs[k] : null),
    },
  };
  const context = { window, navigator: window.navigator, document, Date, RegExp };
  vm.createContext(context);
  vm.runInContext(BOOTSTRAP, context);
  // JSON round trip: objects from the vm realm fail deepStrictEqual otherwise.
  const calls = () => JSON.parse(JSON.stringify((window.dataLayer ?? []).map((args) => Array.from(args))));
  return { context, window, document, attrs, calls, jar, writes, loaded };
}

const GTAG = 'https://www.googletagmanager.com/gtag/js?id=G-TEST123';

const consent = (calls, kind) => calls.filter((c) => c[0] === 'consent' && c[1] === kind).map((c) => c[2]);
const indexOf = (calls, pred) => calls.findIndex(pred);
const ALL_FOUR = ['analytics_storage', 'ad_storage', 'ad_user_data', 'ad_personalization'];

function grantsAds(calls) {
  return calls.some(
    (c) => c[0] === 'consent' && ['ad_storage', 'ad_user_data', 'ad_personalization'].some((k) => c[2][k] === 'granted'),
  );
}

function el(extra = {}) {
  const attrs = { hidden: 'hidden' };
  const listeners = {};
  return {
    nodeType: 1,
    focused: false,
    classList: { contains: () => false },
    parentNode: null,
    setAttribute: (k, v) => (attrs[k] = v),
    removeAttribute: (k) => delete attrs[k],
    hasAttribute: (k) => k in attrs,
    getAttribute: (k) => (k in attrs ? attrs[k] : null),
    addEventListener: (type, fn) => (listeners[type] = fn),
    focus() {
      this.focused = true;
    },
    listeners,
    attrs,
    ...extra,
  };
}

// A minimal banner DOM for banner.js: the banner, its two buttons, the
// preferences button, and document-level click and keydown listeners.
function withBanner(p, { prefs = true } = {}) {
  const docListeners = {};
  const buttons = { granted: el(), denied: el() };
  const banner = el({
    querySelector: (sel) => (sel === 'button' ? buttons.denied : sel.includes('granted') ? buttons.granted : buttons.denied),
    contains: (x) => x === banner || x === buttons.granted || x === buttons.denied,
  });
  const prefsBtn = prefs ? el() : null;
  p.document.getElementById = (id) =>
    id === 'perdita-consent-banner' ? banner : id === 'perdita-consent-prefs' ? prefsBtn : null;
  p.document.addEventListener = (type, fn) => (docListeners[type] = fn);
  vm.runInContext(BANNER, p.context);
  const shown = (x) => !x.hasAttribute('hidden');
  // Escape is only for the banner when focus is inside it.
  const press = (key, defaultPrevented = false, inside = true) => {
    p.document.activeElement = inside ? buttons.denied : null;
    docListeners.keydown({ key, defaultPrevented });
  };
  const click = (target) => {
    let prevented = false;
    docListeners.click({ target, preventDefault: () => (prevented = true) });
    return prevented;
  };
  return {
    banner,
    buttons,
    prefs: prefsBtn,
    bannerShown: () => shown(banner),
    prefsShown: () => !!prefsBtn && shown(prefsBtn),
    accept: () => buttons.granted.listeners.click(),
    decline: () => buttons.denied.listeners.click(),
    press,
    click,
  };
}

/* ---------- opt-in (the default) ---------- */

test('opt-in: a stored Accept is in the consent default, before config sends the page_view', () => {
  const { calls, attrs, loaded } = page({ cookie: 'foo=1; perdita_consent=granted' });
  assert.deepEqual(loaded, [GTAG], 'a stored Accept loads Google\'s tag at page load');
  const c = calls();
  const defaultAt = indexOf(c, (x) => x[0] === 'consent' && x[1] === 'default');
  const configAt = indexOf(c, (x) => x[0] === 'config');
  assert.equal(defaultAt, 0, 'the consent default is the first command in the queue');
  assert.ok(configAt > defaultAt, 'the stored choice must be in place before config');
  assert.equal(consent(c, 'default')[0].analytics_storage, 'granted');
  assert.equal(consent(c, 'update').length, 0, 'no update between the default and config');
  assert.equal(attrs['data-perdita-consent'], 'granted');
});

test('opt-in: a fresh visitor stays denied, Google\'s tag never loads, and config never runs', () => {
  const { calls, attrs, loaded } = page();
  const c = calls();
  assert.deepEqual(loaded, [], 'no Google script before consent');
  assert.deepEqual(consent(c, 'default')[0], {
    analytics_storage: 'denied',
    ad_storage: 'denied',
    ad_user_data: 'denied',
    ad_personalization: 'denied',
  });
  assert.equal(consent(c, 'update').length, 0);
  assert.deepEqual(c.filter((x) => x[0] === 'config' || x[0] === 'js'), []);
  assert.equal(attrs['data-perdita-consent'], 'unset');
});

test('opt-in: a stored Decline stays denied, with no Google tag and no config', () => {
  const { calls, attrs, loaded } = page({ cookie: 'perdita_consent=denied' });
  assert.equal(consent(calls(), 'update').length, 0);
  assert.deepEqual(loaded, []);
  assert.equal(calls().filter((x) => x[0] === 'config').length, 0);
  assert.equal(attrs['data-perdita-consent'], 'denied');
});

test('Global Privacy Control outranks a stored Accept, even with DNT respect off', () => {
  const { calls, attrs } = page({ cookie: 'perdita_consent=granted', gpc: true, respectDnt: false });
  assert.equal(consent(calls(), 'default')[0].analytics_storage, 'denied');
  assert.equal(consent(calls(), 'update').length, 0);
  assert.equal(attrs['data-perdita-consent'], 'dnt');
});

test('Do Not Track outranks a stored Accept when the site respects it', () => {
  const on = page({ cookie: 'perdita_consent=granted', dnt: '1' });
  assert.equal(consent(on.calls(), 'default')[0].analytics_storage, 'denied');
  assert.equal(consent(on.calls(), 'update').length, 0);
  assert.equal(on.attrs['data-perdita-consent'], 'dnt');

  const off = page({ cookie: 'perdita_consent=granted', dnt: '1', respectDnt: false });
  assert.equal(consent(off.calls(), 'default')[0].analytics_storage, 'granted');
  assert.equal(consent(off.calls(), 'update').length, 0);
});

test('ad signals stay denied by default, by a stored Accept or by the banner, in both models', () => {
  for (const model of ['opt_in', 'opt_out']) {
    const stored = page({ cookie: 'perdita_consent=granted', model });
    assert.ok(!grantsAds(stored.calls()), model);
    const fresh = page({ model });
    withBanner(fresh).accept();
    assert.ok(!grantsAds(fresh.calls()), model);
  }
});

test('every consent command sets all four signals', () => {
  for (const opts of [{}, { cookie: 'perdita_consent=granted' }, { model: 'opt_out' }, { adSignals: true, cookie: 'perdita_consent=granted' }]) {
    const p = page(opts);
    const b = withBanner(p);
    b.accept();
    for (const c of p.calls().filter((x) => x[0] === 'consent')) {
      for (const k of ALL_FOUR) assert.ok(k in c[2], `${JSON.stringify(opts)} ${c[1]} is missing ${k}`);
    }
  }
});

test('ad signals follow analytics when the site turns them on', () => {
  const stored = page({ cookie: 'perdita_consent=granted', adSignals: true });
  const d = consent(stored.calls(), 'default')[0];
  for (const k of ALL_FOUR) assert.equal(d[k], 'granted', k);

  const gpc = page({ cookie: 'perdita_consent=granted', adSignals: true, gpc: true });
  assert.ok(!grantsAds(gpc.calls()), 'GPC keeps ad signals off too');

  const out = page({ model: 'opt_out', adSignals: true });
  for (const k of ALL_FOUR) assert.equal(consent(out.calls(), 'default')[0][k], 'granted', k);
});

test('opt-in: clicking Accept grants analytics, then loads Google\'s tag and runs config on the same page', () => {
  const p = page();
  const b = withBanner(p);
  assert.equal(b.bannerShown(), true, 'banner shows for a fresh visitor');
  assert.equal(b.prefsShown(), false);
  const before = p.calls().length;
  b.accept();
  assert.deepEqual(p.calls().slice(before).map((c) => (c[0] === 'js' ? ['js'] : c)), [
    ['consent', 'update', { analytics_storage: 'granted', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' }],
    ['js'],
    ['config', 'G-TEST123'],
  ]);
  assert.deepEqual(p.loaded, [GTAG], 'one loader, added after consent');
  assert.equal(p.window.perditaAnalytics.pvGranted, true);
  assert.match(p.document.cookie, /perdita_consent=granted/);
  assert.equal(b.bannerShown(), false);
  assert.equal(b.prefsShown(), true, 'the Cookie Preferences button appears once a choice is stored');
});

test('opt-in: clicking Decline keeps analytics off and loads nothing from Google', () => {
  const p = page();
  const b = withBanner(p);
  const before = p.calls().length;
  b.decline();
  assert.deepEqual(p.loaded, []);
  assert.deepEqual(p.calls().slice(before), [
    ['consent', 'update', { analytics_storage: 'denied', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' }],
  ]);
  assert.match(p.document.cookie, /perdita_consent=denied/);
});

test('the banner stays hidden under a privacy signal or a stored choice', () => {
  const gpc = withBanner(page({ gpc: true }));
  assert.equal(gpc.bannerShown(), false);
  assert.equal(gpc.prefsShown(), false, 'no preferences button under GPC either');
  const stored = withBanner(page({ cookie: 'perdita_consent=granted' }));
  assert.equal(stored.bannerShown(), false);
  assert.equal(stored.prefsShown(), true);
});

test('a malformed consent cookie reads as no choice', () => {
  const { calls, attrs } = page({ cookie: 'perdita_consent=%E0%A4%A' });
  assert.equal(consent(calls(), 'update').length, 0);
  assert.equal(attrs['data-perdita-consent'], 'unset');
});

/* ---------- opt-out ---------- */

test('opt-out: a fresh visitor starts granted, before config, with no update needed', () => {
  const p = page({ model: 'opt_out' });
  const c = p.calls();
  const d = consent(c, 'default')[0];
  assert.equal(d.analytics_storage, 'granted');
  assert.equal(d.ad_storage, 'denied');
  assert.ok(indexOf(c, (x) => x[0] === 'consent' && x[1] === 'default') < indexOf(c, (x) => x[0] === 'config'));
  assert.equal(consent(c, 'update').length, 0);
  assert.equal(p.attrs['data-perdita-consent'], 'unset');
});

test('opt-out: a stored opt out starts denied', () => {
  const p = page({ model: 'opt_out', cookie: 'perdita_consent=denied' });
  assert.equal(consent(p.calls(), 'default')[0].analytics_storage, 'denied');
  assert.equal(consent(p.calls(), 'update').length, 0);
});

test('opt-out: Global Privacy Control forces denied and hides the banner', () => {
  const p = page({ model: 'opt_out', gpc: true, respectDnt: false });
  assert.equal(consent(p.calls(), 'default')[0].analytics_storage, 'denied');
  assert.equal(consent(p.calls(), 'update').length, 0);
  assert.equal(p.attrs['data-perdita-consent'], 'dnt');
  assert.equal(withBanner(p).bannerShown(), false);

  const accepted = page({ model: 'opt_out', gpc: true, cookie: 'perdita_consent=granted' });
  assert.equal(consent(accepted.calls(), 'default')[0].analytics_storage, 'denied', 'even over a stored Accept');
});

test('opt-out: a respected Do Not Track forces denied, an ignored one does not', () => {
  assert.equal(consent(page({ model: 'opt_out', dnt: '1' }).calls(), 'default')[0].analytics_storage, 'denied');
  assert.equal(consent(page({ model: 'opt_out', dnt: '1', respectDnt: false }).calls(), 'default')[0].analytics_storage, 'granted');
});

test('opt-out: Opt out stores denied, Accept stores granted without a second page_view', () => {
  const p = page({ model: 'opt_out' });
  const b = withBanner(p);
  assert.equal(b.bannerShown(), true);
  const before = p.calls().length;
  b.accept();
  assert.deepEqual(
    p.calls().slice(before).map((c) => c[0] + ':' + (c[2]?.analytics_storage ?? c[1])),
    ['consent:granted'],
    'already granted, so the page_view went out counted and is not resent',
  );

  const q = page({ model: 'opt_out' });
  const bq = withBanner(q);
  bq.decline();
  assert.match(q.document.cookie, /perdita_consent=denied/);
  assert.equal(consent(q.calls(), 'update').at(-1).analytics_storage, 'denied');
});

test('opt-out: Escape closes without recording a choice', () => {
  const p = page({ model: 'opt_out' });
  const b = withBanner(p);
  b.press('Escape');
  assert.equal(b.bannerShown(), false);
  assert.equal(p.writes.length, 0, 'no cookie written');
  assert.equal(consent(p.calls(), 'update').length, 0);
});

/* ---------- Simple Consent Manager migration ---------- */

test('scm_consent=declined is honored and copied into perdita_consent', () => {
  for (const model of ['opt_in', 'opt_out']) {
    const p = page({ model, cookie: 'scm_consent=declined' });
    assert.equal(consent(p.calls(), 'default')[0].analytics_storage, 'denied', model);
    assert.equal(consent(p.calls(), 'update').length, 0, model);
    assert.equal(p.jar.get('perdita_consent'), 'denied', model);
    assert.match(p.writes[0], /Max-Age=31536000; Path=\/; SameSite=Lax; Secure/);
    assert.equal(p.attrs['data-perdita-consent'], 'denied');
    assert.equal(withBanner(p).bannerShown(), false, 'not asked again');
  }
});

test('scm_consent=accepted counts as an Accept, before config', () => {
  const p = page({ cookie: 'scm_consent=accepted' });
  const c = p.calls();
  assert.equal(consent(c, 'default')[0].analytics_storage, 'granted');
  assert.equal(consent(c, 'update').length, 0);
  assert.ok(indexOf(c, (x) => x[1] === 'default') < indexOf(c, (x) => x[0] === 'config'));
  assert.equal(p.jar.get('perdita_consent'), 'granted');
});

test('perdita_consent wins over scm_consent, and nothing is rewritten', () => {
  const p = page({ cookie: 'scm_consent=accepted; perdita_consent=denied' });
  assert.equal(consent(p.calls(), 'update').length, 0);
  assert.equal(p.writes.length, 0);
});

test('an unknown scm_consent value is ignored', () => {
  const p = page({ cookie: 'scm_consent=maybe' });
  assert.equal(p.writes.length, 0);
  assert.equal(p.attrs['data-perdita-consent'], 'unset');
});

test('GPC still wins over a migrated SCM Accept', () => {
  const p = page({ cookie: 'scm_consent=accepted', gpc: true });
  assert.equal(consent(p.calls(), 'update').length, 0);
  assert.equal(p.attrs['data-perdita-consent'], 'dnt');
});

/* ---------- consent-only operation (no measurement ID) ---------- */

test('no measurement ID: consent defaults still apply, and nothing loads or configures', () => {
  const p = page({ id: '', model: 'opt_out' });
  const c = p.calls();
  const d = consent(c, 'default')[0];
  assert.equal(d.analytics_storage, 'granted');
  assert.equal(d.wait_for_update, 500, 'other plugins\' tags may be waiting');
  assert.equal(c.filter((x) => x[0] === 'config' || x[0] === 'js').length, 0);
  assert.equal(typeof p.window.gtag, 'function', 'gtag is defined for the other tags');
});

test('no measurement ID, opt-in: a stored Accept is in the default, before any other tag', () => {
  const p = page({ id: '', cookie: 'perdita_consent=granted' });
  const d = consent(p.calls(), 'default')[0];
  assert.equal(d.analytics_storage, 'granted');
  assert.equal(d.wait_for_update, 500);
  assert.equal(consent(p.calls(), 'update').length, 0);
});

test('no measurement ID: Accept on the banner does not send a page_view of its own', () => {
  const p = page({ id: '' });
  const b = withBanner(p);
  b.accept();
  assert.equal(p.calls().filter((x) => x[0] === 'event').length, 0);
});

test('an existing gtag function is kept, not replaced', () => {
  const attrs = {};
  const seen = [];
  const window = { perditaAnalytics: { id: '', model: 'opt_out' }, location: { protocol: 'https:' }, navigator: {} };
  window.gtag = (...a) => seen.push(a);
  const document = { cookie: '', documentElement: { setAttribute: (k, v) => (attrs[k] = v) } };
  const ctx = { window, navigator: window.navigator, document, Date, RegExp };
  vm.createContext(ctx);
  vm.runInContext(BOOTSTRAP, ctx);
  assert.equal(seen[0][0], 'consent');
});

/* ---------- banner controls ---------- */

test('Cookie Preferences reopens the banner, focuses it, and returns focus on close', () => {
  const p = page({ cookie: 'perdita_consent=denied' });
  const b = withBanner(p);
  assert.equal(b.bannerShown(), false);
  assert.ok(b.click(b.prefs), 'the click is handled');
  assert.equal(b.bannerShown(), true);
  assert.equal(b.prefsShown(), false);
  assert.equal(b.buttons.denied.focused, true, 'focus moves into the banner');
  b.press('Escape');
  assert.equal(b.bannerShown(), false);
  assert.equal(p.jar.get('perdita_consent'), 'denied', 'Escape on a reopened banner changes nothing');
  assert.equal(p.writes.length, 0);
  assert.equal(b.prefs.focused, true, 'focus goes back to the button that opened it');
});

test('a reopened opt-in banner can switch Decline to Accept, which loads the tag and runs config', () => {
  const p = page({ cookie: 'perdita_consent=denied' });
  const b = withBanner(p);
  b.click(b.prefs);
  const before = p.calls().length;
  b.accept();
  assert.deepEqual(p.calls().slice(before).map((c) => c[0]), ['consent', 'js', 'config']);
  assert.deepEqual(p.loaded, [GTAG]);
  assert.equal(p.jar.get('perdita_consent'), 'granted');
});

test('any link to #perdita-cookie-preferences reopens the banner, from a child element too', () => {
  const p = page({ cookie: 'perdita_consent=granted' });
  const b = withBanner(p);
  const link = el({ getAttribute: (k) => (k === 'href' ? 'https://example.test/#perdita-cookie-preferences' : null) });
  const span = el({ getAttribute: () => null, parentNode: link });
  link.parentNode = p.document;
  assert.ok(b.click(span));
  assert.equal(b.bannerShown(), true);

  const other = el({ getAttribute: (k) => (k === 'href' ? '#top' : null) });
  other.parentNode = p.document;
  b.press('Escape');
  assert.equal(b.click(other), false, 'other links are left alone');
});

test('the preferences class works as a trigger', () => {
  const p = page({ cookie: 'perdita_consent=granted' });
  const b = withBanner(p);
  const btn = el({ classList: { contains: (c) => c === 'perdita-cookie-preferences' }, getAttribute: () => null });
  btn.parentNode = p.document;
  b.click(btn);
  assert.equal(b.bannerShown(), true);
});

test('under GPC a preferences link does nothing but is still kept from jumping', () => {
  const p = page({ gpc: true });
  const b = withBanner(p);
  const link = el({ getAttribute: (k) => (k === 'href' ? '#perdita-cookie-preferences' : null) });
  link.parentNode = p.document;
  assert.ok(b.click(link));
  assert.equal(b.bannerShown(), false);
});

test('opt-in: Escape inside the banner on a first visit closes it and saves nothing', () => {
  const p = page();
  const b = withBanner(p);
  b.press('Escape');
  assert.equal(b.bannerShown(), false);
  assert.equal(p.writes.length, 0, 'no year-long decline from a keypress');
  assert.equal(consent(p.calls(), 'update').length, 0);
});

test('Escape with focus outside the banner (a theme menu, say) is left alone', () => {
  for (const model of ['opt_in', 'opt_out']) {
    const p = page({ model });
    const b = withBanner(p);
    b.press('Escape', false, false);
    assert.equal(b.bannerShown(), true, model);
    assert.equal(p.writes.length, 0, model);
  }
});

/* ---------- at most one resent page_view per page ---------- */

const pageViews = (p) => p.calls().filter((c) => c[0] === 'event' && c[1] === 'page_view').length;

const configs = (p) => p.calls().filter((c) => c[0] === 'config').length;

test('opt-in: Decline then Accept on the same page runs config once, with no extra page_view', () => {
  const p = page();
  const b = withBanner(p);
  b.decline();
  b.click(b.prefs);
  b.accept();
  assert.equal(configs(p), 1);
  assert.equal(pageViews(p), 0);
  assert.equal(p.loaded.length, 1);
});

test('opt-in: Accept, Decline, Accept on one page loads the tag and runs config once', () => {
  const p = page();
  const b = withBanner(p);
  b.accept();
  b.click(b.prefs);
  b.decline();
  b.click(b.prefs);
  b.accept();
  assert.equal(configs(p), 1);
  assert.equal(pageViews(p), 0);
  assert.equal(p.loaded.length, 1);
});

test('opt-in: a consent update from another banner (Simple Consent Manager) loads the tag too', () => {
  const p = page({ scmBanner: true });
  assert.deepEqual(p.loaded, []);
  // SCM's banner pushes through its own gtag shim, straight to the dataLayer.
  vm.runInContext("(function(){function g(){window.dataLayer.push(arguments);} g('consent','update',{analytics_storage:'granted'});})()", p.context);
  assert.deepEqual(p.loaded, [GTAG]);
  const c = p.calls();
  assert.ok(indexOf(c, (x) => x[1] === 'update') < indexOf(c, (x) => x[0] === 'config'), 'config runs after the grant');
  assert.equal(configs(p), 1);
  // A later grant changes nothing.
  vm.runInContext("window.gtag('consent','update',{analytics_storage:'granted'})", p.context);
  assert.equal(p.loaded.length, 1);
  assert.equal(configs(p), 1);
});

test('opt-in: an update that denies analytics loads nothing', () => {
  const p = page();
  vm.runInContext("window.gtag('consent','update',{analytics_storage:'denied'})", p.context);
  assert.deepEqual(p.loaded, []);
  assert.equal(configs(p), 0);
});

test('opt-in under GPC: nothing can load Google\'s tag', () => {
  const p = page({ gpc: true });
  vm.runInContext("window.gtag('consent','update',{analytics_storage:'granted'})", p.context);
  assert.deepEqual(p.loaded, []);
  assert.equal(configs(p), 0);
});

test('opt-out: no stored choice adds Google\'s loader once and runs config at page load', () => {
  const p = page({ model: 'opt_out' });
  assert.deepEqual(p.loaded, [GTAG]);
  assert.equal(configs(p), 1);
});

test('opt-out: a stored opt out adds no loader and runs no config', () => {
  for (const cookie of ['perdita_consent=denied', 'scm_consent=declined']) {
    const p = page({ model: 'opt_out', cookie });
    assert.deepEqual(p.loaded, [], cookie);
    assert.equal(configs(p), 0, cookie);
  }
});

test('opt-out: GPC, or a respected DNT, adds no loader and runs no config', () => {
  for (const sig of [{ gpc: true }, { dnt: '1' }]) {
    const p = page({ model: 'opt_out', ...sig });
    assert.deepEqual(p.loaded, [], JSON.stringify(sig));
    assert.equal(configs(p), 0, JSON.stringify(sig));
  }
  assert.deepEqual(page({ model: 'opt_out', dnt: '1', respectDnt: false }).loaded, [GTAG], 'an ignored DNT changes nothing');
});

test('opt-out: Opt out on the page sends a denied update and no second loader', () => {
  const p = page({ model: 'opt_out' });
  withBanner(p).decline();
  assert.deepEqual(p.loaded, [GTAG]);
  assert.equal(consent(p.calls(), 'update').at(-1).analytics_storage, 'denied');
  assert.equal(configs(p), 1);
});

test('opt-out: a fresh visitor\'s page_view already counted, so Accept sends none', () => {
  const p = page({ model: 'opt_out' });
  assert.equal(p.window.perditaAnalytics.pvGranted, true);
  const b = withBanner(p);
  b.decline();
  b.click(b.prefs);
  b.accept();
  assert.equal(pageViews(p), 0);
});

test('opt-out: a stored opt out, then Accept, loads the tag and runs config once, on the same page', () => {
  const p = page({ model: 'opt_out', cookie: 'perdita_consent=denied' });
  assert.deepEqual(p.loaded, []);
  const b = withBanner(p);
  b.click(b.prefs);
  b.accept();
  b.click(b.prefs);
  b.accept();
  assert.deepEqual(p.loaded, [GTAG]);
  assert.equal(p.calls().filter((c) => c[0] === 'config').length, 1);
  assert.equal(pageViews(p), 0);
});

test('GPC: no config runs and nothing loads in either model, even over a stored Accept', () => {
  for (const model of ['opt_in', 'opt_out']) {
    const p = page({ model, cookie: 'perdita_consent=granted', gpc: true });
    assert.notEqual(p.window.perditaAnalytics.pvGranted, true, model);
    assert.equal(p.calls().filter((c) => c[0] === 'config').length, 0, model);
    assert.deepEqual(p.loaded, [], model);
  }
});

/* ---------- SCM's banner still on the page ---------- */

test('with SCM\'s banner kept, scm_consent is the live choice and is not copied', () => {
  const p = page({ scmBanner: true, cookie: 'perdita_consent=granted; scm_consent=declined', model: 'opt_out' });
  assert.equal(consent(p.calls(), 'default')[0].analytics_storage, 'denied');
  assert.equal(p.writes.length, 0);
  const q = page({ scmBanner: true, cookie: 'perdita_consent=denied', model: 'opt_out' });
  assert.equal(q.attrs['data-perdita-consent'], 'denied', 'no SCM cookie: perdita_consent still counts');
});

test('Escape does nothing when the banner is hidden or another handler took it', () => {
  const p = page();
  const b = withBanner(p);
  b.press('Escape', true);
  assert.equal(b.bannerShown(), true, 'defaultPrevented is respected');
  const q = page({ cookie: 'perdita_consent=granted' });
  const bq = withBanner(q);
  bq.press('Escape');
  assert.equal(q.writes.length, 0);
});

test('the banner works without the preferences button', () => {
  const p = page();
  const b = withBanner(p, { prefs: false });
  b.accept();
  assert.equal(b.bannerShown(), false);
});

/* ---------- every path: the default comes first, config never precedes it ---------- */

test('every path: one consent default, first in the queue, and no update or config ahead of it', () => {
  const cookies = ['', 'perdita_consent=granted', 'perdita_consent=denied', 'scm_consent=accepted', 'scm_consent=declined', 'perdita_consent=bogus'];
  const privacy = [{}, { gpc: true }, { dnt: '1' }, { dnt: '1', respectDnt: false }];
  let paths = 0;
  for (const model of ['opt_in', 'opt_out']) {
    for (const id of ['G-TEST123', '']) {
      for (const cookie of cookies) {
        for (const sig of privacy) {
          for (const scmBanner of [false, true]) {
            for (const banner of [false, true]) {
              const opts = { model, id, cookie, scmBanner, ...sig };
              const p = page(opts);
              if (banner) withBanner(p);
              const c = p.calls();
              const label = JSON.stringify({ ...opts, banner });
              const defaults = c.filter((x) => x[0] === 'consent' && x[1] === 'default');
              const configAt = indexOf(c, (x) => x[0] === 'config');
              const updateAt = indexOf(c, (x) => x[0] === 'consent' && x[1] === 'update');
              assert.equal(defaults.length, 1, `${label}: exactly one consent default`);
              assert.deepEqual(c[0].slice(0, 2), ['consent', 'default'], `${label}: the default is the first command`);
              assert.equal(updateAt, -1, `${label}: page load sends no consent update, the default already carries the state`);
              const configured = !!id && defaults[0][2].analytics_storage === 'granted';
              assert.equal(c.filter((x) => x[0] === 'config').length, configured ? 1 : 0, `${label}: config runs once with an ID while granted, never otherwise`);
              assert.equal(p.loaded.length, configured ? 1 : 0, `${label}: the bootstrap loads gtag.js only while granted`);
              if (configured) {
                assert.ok(configAt > indexOf(c, (x) => x[0] === 'js'), `${label}: js before config`);
                assert.equal(
                  p.window.perditaAnalytics.pvGranted,
                  defaults[0][2].analytics_storage === 'granted',
                  `${label}: pvGranted matches the state config ran under`,
                );
              }
              paths++;
            }
          }
        }
      }
    }
  }
  assert.equal(paths, 384);
});

test('opt-out: the banner never sends config, and its choices come after the default and config', () => {
  for (const choose of ['accept', 'decline']) {
    const p = page({ model: 'opt_out' });
    const b = withBanner(p);
    b[choose]();
    const c = p.calls();
    assert.equal(c.filter((x) => x[0] === 'config').length, 1, `${choose}: config only from the bootstrap`);
    const configAt = indexOf(c, (x) => x[0] === 'config');
    c.forEach((x, i) => {
      if (x[0] === 'consent' && x[1] === 'update') assert.ok(i > configAt, `${choose}: a banner update follows config`);
    });
  }
});

test('opt-in: config runs only after Accept, after the grant, and never after Decline', () => {
  const a = page();
  withBanner(a).accept();
  const c = a.calls();
  assert.equal(configs(a), 1);
  assert.ok(indexOf(c, (x) => x[1] === 'update') < indexOf(c, (x) => x[0] === 'config'));
  const d = page();
  withBanner(d).decline();
  assert.equal(configs(d), 0);
});
