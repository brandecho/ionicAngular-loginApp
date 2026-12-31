import { Injectable, inject, signal } from '@angular/core';
import { Capacitor } from '@capacitor/core';
import { BackgroundGeolocation } from '@capgo/background-geolocation';
import { environment } from '../../environments/environment';
import { ApiService } from '../api/api.service';
import { ApiVenueRow } from '../api/api.models';

const SIGNATURE_KEY = 'mvc_geofences';
/** iOS watches at most 20 regions per app. */
const MAX_GEOFENCES = 20;
const DEFAULT_RADIUS_M = 500;

export type ArrivalAlertsResult = 'on' | 'needs_always' | 'denied' | 'error';

/**
 * Watches a geofence around each venue the member is on the list for. When the
 * phone crosses one, the phone's own system (not this web code) reports it to
 * POST /arrivals, so it works with the app closed. The server decides who hears.
 */
@Injectable({ providedIn: 'root' })
export class ArrivalAlertsService {
  private api = inject(ApiService);

  /** Geofencing only exists in the installed app. */
  readonly supported = Capacitor.isNativePlatform();
  /** Whether THIS phone is watching. */
  readonly active = signal(false);

  /** Member turned alerts on: ask for permission, then start watching. */
  async enable(): Promise<ArrivalAlertsResult> {
    try {
      // Android insists on two separate steps: "while using", then "all the time".
      const first = await BackgroundGeolocation.requestPermissions({ permissions: ['location'] });
      if (first.location !== 'granted') return 'denied';
      await BackgroundGeolocation.requestPermissions({ permissions: ['backgroundLocation'] });
      if (!(await this.hasAlwaysPermission())) return 'needs_always';
      await this.arm();
      return 'on';
    } catch (e) {
      console.warn('[arrival] enable failed', e);
      return 'error';
    }
  }

  async disable(): Promise<void> {
    await this.api.disableArrivalAlerts();
    await this.stopWatching();
  }

  /** At launch: pick up venue changes and renew the phone's token. */
  async sync(optedIn: boolean): Promise<void> {
    if (!this.supported) return;
    try {
      if (optedIn && (await this.hasAlwaysPermission())) await this.arm();
      else await this.stopWatching();
    } catch (e) {
      console.warn('[arrival] sync failed', e);
    }
  }

  /** Forget everything on this phone (also used at sign-out). */
  async stopWatching(): Promise<void> {
    this.active.set(false);
    if (!this.supported) return;
    store(SIGNATURE_KEY, null);
    await BackgroundGeolocation.removeAllGeofences();
    await BackgroundGeolocation.clearGeofenceQueue();
  }

  openSettings(): Promise<void> {
    return BackgroundGeolocation.openSettings();
  }

  private async hasAlwaysPermission(): Promise<boolean> {
    const s = await BackgroundGeolocation.checkPermissions();
    return s.backgroundLocation === 'granted' || s.backgroundLocation === 'always';
  }

  private async arm(): Promise<void> {
    const { token, venues } = await this.api.enableArrivalAlerts();
    const headers = { Authorization: `Bearer ${token}` };
    const fences = (await nearest(venues)).map((v) => ({
      identifier: v.id,
      latitude: Number(v.lat),
      longitude: Number(v.lng),
      radius: Number(v.geofence_radius) || DEFAULT_RADIUS_M,
    }));

    // Re-adding a geofence reports an entry straight away if you're inside it,
    // so leave them alone when nothing has changed.
    const signature = JSON.stringify(fences);
    const { regions } = await BackgroundGeolocation.getMonitoredGeofences();
    if (read(SIGNATURE_KEY) === signature && regions.length === fences.length) {
      await BackgroundGeolocation.updateHeaders({ headers });
    } else {
      store(SIGNATURE_KEY, null);
      await BackgroundGeolocation.removeAllGeofences();
      await BackgroundGeolocation.setupGeofencing({
        url: `${environment.apiBaseUrl}/arrivals`,
        headers,
        notifyOnEntry: true,
        notifyOnExit: false,
        backgroundLocation: true,
        requestPermissions: false,
      });
      for (const f of fences) await BackgroundGeolocation.addGeofence(f);
      store(SIGNATURE_KEY, signature);
    }
    this.active.set(true);
  }
}

/** The closest venues, when there are more than a phone can watch. */
async function nearest(venues: ApiVenueRow[]): Promise<ApiVenueRow[]> {
  const located = venues.filter((v) => Number(v.lat) && Number(v.lng));
  if (located.length <= MAX_GEOFENCES) return located;
  const here = await new Promise<GeolocationPosition | null>((resolve) =>
    navigator.geolocation.getCurrentPosition(resolve, () => resolve(null), {
      timeout: 8000,
      maximumAge: 600_000,
    }),
  );
  if (!here) return located.slice(0, MAX_GEOFENCES);
  const { latitude, longitude } = here.coords;
  const squeeze = Math.cos((latitude * Math.PI) / 180);
  const distance = (v: ApiVenueRow) =>
    Math.hypot(Number(v.lat) - latitude, (Number(v.lng) - longitude) * squeeze);
  return located.sort((a, b) => distance(a) - distance(b)).slice(0, MAX_GEOFENCES);
}

function read(key: string): string | null {
  try {
    return localStorage.getItem(key);
  } catch {
    return null;
  }
}
function store(key: string, value: string | null): void {
  try {
    if (value === null) localStorage.removeItem(key);
    else localStorage.setItem(key, value);
  } catch {
    /* ignore */
  }
}
