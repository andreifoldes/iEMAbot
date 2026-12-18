/**
 * Render tests for the Phone sensing settings page (PhoneSensingPanel, SensingUnitRow), loaded through Vite's SSR
 * loader like installPrompt.render.test.mts. Run with `npm test`.
 */
import { after, before, describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { createElement, type ComponentType } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { createServer, type ViteDevServer } from 'vite';
import react from '@vitejs/plugin-react';
import '../lib/testI18n.mts';
import type { UnitStatus } from '../lib/phoneSensing.ts';
import type { PhoneSensingPanelProps } from './PhoneSensingPanel.tsx';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));

let vite: ViteDevServer;
before(async () => {
  vite = await createServer({
    root: ROOT, configFile: false, plugins: [react()], appType: 'custom',
    server: { middlewareMode: true, hmr: false, ws: false, watch: null },
    optimizeDeps: { noDiscovery: true, include: [] }, logLevel: 'error',
  });
});
after(async () => { await vite.close(); });

const settings = { light: false, activity: false, accelerometer: false, accelBeforeMin: 10, accelAfterMin: 10, accelHz: 20, usage: '' as const,
  uploadNetwork: 'wifi_preferred' as const, wifiFallbackHours: 24, participantNetwork: true };
const unit = (extra: Partial<UnitStatus>): UnitStatus => ({
  unit: 'location', consent: 'optional', window: 'continuous', on: false, available: true, tier: 'gms', needs: [], lastSampleAt: 0, ...extra,
});
const noop = () => {};

async function render(units: UnitStatus[] | null, extra: Partial<PhoneSensingPanelProps> = {}): Promise<string> {
  const { PhoneSensingPanel } = (await vite.ssrLoadModule('/src/components/PhoneSensingPanel.tsx')) as { PhoneSensingPanel: ComponentType<PhoneSensingPanelProps> };
  const html = renderToStaticMarkup(createElement(PhoneSensingPanel, {
    settings, status: null, units, onConsent: noop, onPermission: noop, onAllowActivity: noop, onOpenUsageAccess: noop, onWaitForWifi: noop, ...extra,
  }));
  return html.replace(/<[^>]+>/g, ' ').replace(/&#x27;/g, "'").replace(/&quot;/g, '"').replace(/\s+/g, ' ');
}
async function renderHtml(units: UnitStatus[] | null): Promise<string> {
  const { PhoneSensingPanel } = (await vite.ssrLoadModule('/src/components/PhoneSensingPanel.tsx')) as { PhoneSensingPanel: ComponentType<PhoneSensingPanelProps> };
  return renderToStaticMarkup(createElement(PhoneSensingPanel, {
    settings, status: null, units, onConsent: noop, onPermission: noop, onAllowActivity: noop, onOpenUsageAccess: noop, onWaitForWifi: noop,
  }));
}

describe('PhoneSensingPanel', () => {
  it('lists every sensor the phone reports with its name, description and window', async () => {
    const text = await render([
      unit({ unit: 'battery', consent: 'required', on: true }),
      unit({ unit: 'location', window: 'availability' }),
      unit({ unit: 'calls', window: 'response' }),
    ]);
    assert.match(text, /Battery level/);
    assert.match(text, /Your battery percentage/);
    assert.match(text, /Records all day\./);
    assert.match(text, /Location/);
    assert.match(text, /Records while a questionnaire can be answered\./);
    assert.match(text, /Phone calls/);
    assert.match(text, /Records while you answer\./);
  });

  it('tells the participant that the phone model and Android version are sent with the data, and what is not', async () => {
    const text = await render([unit({ unit: 'battery', consent: 'required', on: true })]);
    assert.match(text, /Each upload also says which phone it came from: its make, model and Android version/);
    assert.match(text, /not its serial number, IMEI or Android ID/);
  });

  it('shows a required sensor locked and without a switch, an optional one as a labelled switch', async () => {
    const html = await renderHtml([unit({ unit: 'battery', consent: 'required', on: true }), unit({ unit: 'wifi' }), unit({ unit: 'steps', on: true })]);
    // The two optional sensors, plus the upload section's "Wait for Wi-Fi" switch; the required sensor has none.
    assert.equal((html.match(/role="switch"/g) ?? []).length, 3);
    assert.doesNotMatch(html, /aria-labelledby="sensing-battery-title"[^>]*role="switch"|role="switch"[^>]*aria-labelledby="sensing-battery-title"/); // the two optional sensors; the upload switch only appears when the study allows the choice? see below
    assert.match(html, /Required by this study/);
    assert.match(html, /aria-checked="false"[^>]*aria-labelledby="sensing-wifi-title"|aria-labelledby="sensing-wifi-title"[^>]*aria-checked="false"/);
    assert.match(html, /aria-checked="true"[^>]*aria-labelledby="sensing-steps-title"|aria-labelledby="sensing-steps-title"[^>]*aria-checked="true"/);
    assert.match(html, /min-h-11/);
  });

  it('offers the first missing permission of a sensor that is on, with a hint', async () => {
    const text = await render([unit({ on: true, needs: ['location', 'background_location'] })]);
    assert.match(text, /Not recording yet\. Android needs your permission to use the location\./);
    assert.match(text, /Allow location/);
    assert.doesNotMatch(text, /all the time/);
    const usage = await render([unit({ unit: 'usage', consent: 'required', on: true, needs: ['usage_access'] })]);
    assert.match(usage, /Open Usage access settings/);
  });

  it('does not ask for permissions of a sensor that is off', async () => {
    const text = await render([unit({ on: false, needs: ['location'] })]);
    assert.doesNotMatch(text, /Allow location/);
    assert.doesNotMatch(text, /Not recording yet/);
  });

  it('mentions basic mode only for the platform and raw tiers', async () => {
    assert.doesNotMatch(await render([unit({ on: true, tier: 'gms' })]), /Basic mode/);
    assert.match(await render([unit({ on: true, tier: 'platform' })]), /Basic mode/);
    assert.match(await render([unit({ on: true, tier: 'raw' })]), /Basic mode/);
  });

  it('says so when the phone cannot record a sensor', async () => {
    assert.match(await render([unit({ unit: 'steps', available: false })]), /This phone cannot record this\./);
  });

  it('keeps the upload section', async () => {
    const text = await render([unit({ unit: 'battery', consent: 'required', on: true })]);
    assert.match(text, /Wait for Wi-Fi/);
    assert.match(text, /Nothing sent yet\./);
  });

  it('falls back to the original sensors while the phone has not answered', async () => {
    const text = await render(null, { settings: { ...settings, light: true } });
    assert.match(text, /Ambient light/);
    assert.match(text, /This phone has no light sensor\.|measured when you open and finish a questionnaire/);
  });
});
