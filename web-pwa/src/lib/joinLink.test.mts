import test from 'node:test';
import assert from 'node:assert/strict';
import { claimLaunchUrl, joinNeedsConfirmation, parseJoinLink } from './joinLink.ts';

/** A minimal sessionStorage stand-in: survives "page loads" in a test the way the real one survives a reload. */
function memoryStore(): Pick<Storage, 'getItem' | 'setItem'> {
  const data = new Map<string, string>();
  return { getItem: (k) => data.get(k) ?? null, setItem: (k, v) => { data.set(k, v); } };
}

test('parses server, key and participant id', () => {
  assert.deepEqual(parseJoinLink('esmira://join?server=https%3A%2F%2Fexample.org&key=demo&pid=p1'), {
    server: 'https://example.org/esmira/', key: 'demo', pid: 'p1',
  });
});

test('server and pid are optional', () => {
  assert.deepEqual(parseJoinLink('esmira://join?key=abc'), { server: null, key: 'abc', pid: '' });
});

test('rejects other schemes/hosts, a missing key, and an unusable server', () => {
  assert.equal(parseJoinLink('https://example.org/?key=abc'), null);
  assert.equal(parseJoinLink('esmira://other?key=abc'), null);
  assert.equal(parseJoinLink('esmira://join?server=https://example.org'), null);
  assert.equal(parseJoinLink('esmira://join?key=abc&server=javascript://x'), null);
  assert.equal(parseJoinLink('not a url'), null);
});

test('does not depend on how URL splits host and path (Chromium vs Node)', () => {
  assert.deepEqual(parseJoinLink('esmira://join/?key=abc'), { server: null, key: 'abc', pid: '' });
  assert.deepEqual(parseJoinLink('ESMIRA://join?key=abc#frag'), { server: null, key: 'abc', pid: '' });
  assert.equal(parseJoinLink('esmira://joinx?key=abc'), null);
  assert.equal(parseJoinLink('esmira://join/extra?key=abc'), null);
});

test('a remote server must be https; plain http is only for the machine itself (development)', () => {
  assert.equal(parseJoinLink('esmira://join?server=http%3A%2F%2Fexample.org&key=abc'), null);
  assert.equal(parseJoinLink('esmira://join?server=http%3A%2F%2F192.168.1.20&key=abc'), null);
  assert.deepEqual(parseJoinLink('esmira://join?server=http%3A%2F%2F10.0.2.2%3A8080&key=abc'), { server: 'http://10.0.2.2:8080/esmira/', key: 'abc', pid: '' });
  assert.deepEqual(parseJoinLink('esmira://join?server=http%3A%2F%2Flocalhost&key=abc'), { server: 'http://localhost/esmira/', key: 'abc', pid: '' });
  assert.ok(parseJoinLink('esmira://join?server=https%3A%2F%2Fexample.org&key=abc'));
});

test('a link needs the participant\'s yes unless it names the server the app already uses (or none)', () => {
  const link = (server: string | null) => ({ server, key: 'k', pid: '' });
  assert.equal(joinNeedsConfirmation(link(null), null), 'none', 'no server in the link');
  assert.equal(joinNeedsConfirmation(link(null), 'https://a.example/esmira/'), 'none');
  assert.equal(joinNeedsConfirmation(link('https://a.example/esmira/'), 'https://a.example/esmira/'), 'none', 'same server');
  assert.equal(joinNeedsConfirmation(link('https://a.example/esmira/'), null), 'new', 'first run');
  assert.equal(joinNeedsConfirmation(link('https://evil.example/esmira/'), 'https://a.example/esmira/'), 'switch');
});

test('a launch link is claimed once per session, so the page reload it causes does not follow it again', () => {
  const store = memoryStore();
  const url = 'esmira://join?server=http%3A%2F%2Flocalhost%3A8081&key=demo&pid=p1';
  assert.equal(claimLaunchUrl(url, store), true, 'first load of the session follows the link');
  assert.equal(claimLaunchUrl(url, store), false, 'the reload it triggers sees the same launch URL and must not follow it');
  assert.equal(claimLaunchUrl('esmira://join?key=other', store), true, 'a different link is a new invitation');
  assert.equal(claimLaunchUrl('esmira://join?key=other', store), false);
});

test('replaying one launch URL across many page loads navigates exactly once (the flashing reload loop)', () => {
  const store = memoryStore(); // sessionStorage: same for every load of the page
  const launchUrl = 'esmira://join?server=http%3A%2F%2Flocalhost%3A8081&key=demo&pid=p1';
  let navigations = 0;
  for (let load = 0; load < 50; load++) {
    // Capacitor's getLaunchUrl() returns the same URL on every load; each navigation is another load.
    if (claimLaunchUrl(launchUrl, store)) navigations++;
  }
  assert.equal(navigations, 1);
});

test('without usable storage a launch link is not followed (it cannot be told apart from a replay)', () => {
  const url = 'esmira://join?key=demo';
  assert.equal(claimLaunchUrl(url, null), false);
  const broken = { getItem: () => { throw new Error('blocked'); }, setItem: () => { throw new Error('blocked'); } };
  assert.equal(claimLaunchUrl(url, broken), false);
  const readOnly = { getItem: () => null, setItem: () => { throw new Error('quota'); } };
  assert.equal(claimLaunchUrl(url, readOnly), false, 'a claim that cannot be recorded would loop, so refuse it');
});
