/**
 * One sensor in the Phone sensing settings page: icon, name, what is recorded, when, and either a lock (the study
 * requires it) or a switch (the participant decides). A switched-on sensor that still lacks an Android permission shows
 * a button for the next one to grant. State is always written out (On / Off / Required), never only by colour.
 */

import {
  Activity, AlertTriangle, BatteryMedium, Footprints, Lock, MapPin, Move, MonitorSmartphone, PhoneCall,
  Settings as SettingsIcon, Smartphone, Sun, Wifi,
} from 'lucide-react';
import type { ComponentType } from 'react';
import { cn } from '../lib/utils';
import { t } from '../lib/i18n';
import type { PermissionKind, UnitStatus } from '../lib/phoneSensing';
import type { SensingUnit } from '../lib/sensingCapabilities';
import { NEED_TEXT, unitRowModel } from '../lib/sensingUnitsView';

const ICONS: Record<SensingUnit, ComponentType<{ size?: number; 'aria-hidden'?: boolean | 'true' }>> = {
  light: Sun,
  activity: Activity,
  accelerometer: Move,
  usage: Smartphone,
  battery: BatteryMedium,
  screen: MonitorSmartphone,
  steps: Footprints,
  location: MapPin,
  wifi: Wifi,
  calls: PhoneCall,
};

export interface SensingUnitRowProps {
  unit: UnitStatus;
  /** The participant moved the switch (optional sensors only). */
  onConsent: (unit: SensingUnit, on: boolean) => void;
  /** The participant asked for the missing permission. */
  onPermission: (kind: PermissionKind) => void;
}

export function SensingUnitRow({ unit, onConsent, onPermission }: SensingUnitRowProps) {
  const m = unitRowModel(unit);
  const Icon = ICONS[m.unit];
  const titleId = `sensing-${m.unit}-title`;
  const descId = `sensing-${m.unit}-desc`;
  const ready = m.on && !m.need && !m.unavailable;
  return (
    <li className="px-3 py-3 rounded-xl bg-surface-container-high dark:bg-surface-container-highest">
      <div className="flex items-start gap-3">
        <span className={cn('p-2 rounded-full shrink-0',
          ready
            ? 'bg-green-50 dark:bg-green-500/10 text-green-700 dark:text-green-400'
            : 'bg-surface-container dark:bg-surface-container-high text-on-surface-variant')}>
          <Icon size={18} aria-hidden="true" />
        </span>
        <div className="flex-1 min-w-0">
          <p id={titleId} className="font-semibold text-sm text-on-surface">{t(m.titleKey)}</p>
          <p id={descId} className="text-xs text-on-surface-variant mt-0.5">
            {t(m.detailKey)} {t(m.windowKey)}
          </p>
          {m.locked && (
            <p className="text-xs font-semibold text-on-surface mt-1 flex items-center gap-1.5">
              <Lock size={13} aria-hidden="true" />{t('pwa_sensing_required')}
            </p>
          )}
          {m.unavailable && (
            <p className="text-xs font-semibold text-amber-700 dark:text-amber-400 mt-1 flex items-center gap-1.5">
              <AlertTriangle size={13} aria-hidden="true" />{t('pwa_sensing_unit_unavailable')}
            </p>
          )}
          {m.tierKey && <p className="text-xs text-on-surface-variant mt-1">{t(m.tierKey)}</p>}
          {m.lastSampleAt > 0 && (
            <p className="text-xs text-on-surface-variant mt-1">{t('pwa_sensing_last_reading', new Date(m.lastSampleAt).toLocaleString())}</p>
          )}
        </div>
        {m.hasSwitch && (
          <button onClick={() => onConsent(m.unit, !m.on)} role="switch" aria-checked={m.on}
            aria-labelledby={titleId} aria-describedby={descId}
            className="flex items-center gap-2 shrink-0 min-h-11 min-w-11 justify-end">
            <span className="text-xs font-bold text-on-surface" aria-hidden="true">{m.on ? t('pwa_sensing_on') : t('pwa_sensing_off')}</span>
            <span aria-hidden="true" className={cn('w-11 h-6 rounded-full transition-colors relative shrink-0', m.on ? 'bg-primary' : 'bg-outline')}>
              <span className={cn('absolute top-0.5 w-5 h-5 rounded-full bg-white shadow transition-all', m.on ? 'left-[22px]' : 'left-0.5')} />
            </span>
          </button>
        )}
      </div>
      {m.need && (
        <div className="mt-2 ml-11 flex flex-col items-start gap-2">
          <p className="text-xs font-semibold text-amber-700 dark:text-amber-400 flex items-start gap-1.5">
            <AlertTriangle size={13} className="shrink-0 mt-0.5" aria-hidden="true" />{t(NEED_TEXT[m.need].hint)}
          </p>
          <button onClick={() => onPermission(m.need!)}
            className="inline-flex items-center gap-1.5 text-sm font-bold px-3 py-2 min-h-11 rounded-full bg-primary text-on-primary active:scale-95 hover:brightness-110 transition-all">
            <SettingsIcon size={15} aria-hidden="true" />{t(NEED_TEXT[m.need].button)}
          </button>
        </div>
      )}
    </li>
  );
}
