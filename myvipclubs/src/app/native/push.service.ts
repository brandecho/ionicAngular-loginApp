import { Injectable, NgZone, inject } from '@angular/core';
import { Capacitor } from '@capacitor/core';
import { Router } from '@angular/router';
import { Pushwoosh } from 'pushwoosh-capacitor-plugin';
import { environment } from '../../environments/environment';

/**
 * Receives push alerts through Pushwoosh. The device is registered under the
 * signed-in account's id, which is how the server addresses a venue's team.
 *
 * Does nothing in a browser, or until environment.pushwooshAppCode is set.
 */
@Injectable({ providedIn: 'root' })
export class PushService {
  private router = inject(Router);
  private zone = inject(NgZone);
  private started = false;
  private signedIn = false;
  /** Where a tapped push wants to go, if it was tapped before sign-in was restored. */
  private pendingUrl: string | null = null;

  private get available(): boolean {
    return Capacitor.isNativePlatform() && !!environment.pushwooshAppCode;
  }

  /** Call once at launch, so a push that opened the app isn't missed. */
  start(): void {
    if (this.started || !this.available) return;
    this.started = true;
    Pushwoosh.pushOpenedCallback((event, error) => {
      if (error || !event) return;
      const url = targetUrl(event.notification);
      if (url) this.zone.run(() => this.open(url));
    });
    Pushwoosh.onDeviceReady({ appid: environment.pushwooshAppCode });
  }

  /** Link this phone to the signed-in account. Returns a waiting deep link, if any. */
  signIn(accountId: string): string | null {
    this.signedIn = true;
    if (this.available) {
      Pushwoosh.setUserId(accountId);
      Pushwoosh.registerDevice().catch((e) => console.warn('[push] register failed', e));
    }
    const url = this.pendingUrl;
    this.pendingUrl = null;
    return url;
  }

  /** Stop alerts on this phone, so a signed-out phone never shows VIP names. */
  async signOut(): Promise<void> {
    this.signedIn = false;
    this.pendingUrl = null;
    if (!this.available) return;
    await Pushwoosh.unregisterDevice().catch((e) => console.warn('[push] unregister failed', e));
  }

  private open(url: string): void {
    if (this.signedIn) this.router.navigateByUrl(url);
    else this.pendingUrl = url;
  }
}

/** Android delivers the push as a JSON string, iOS as an object; custom data may itself be a string. */
export function targetUrl(notification: unknown): string | null {
  const n = parse(notification);
  const data = parse(n?.['userdata'] ?? n?.['u']);
  const id = (key: string) => (data?.[key] ? encodeURIComponent(String(data[key])) : '');
  if (data?.['screen'] === 'arrival' && id('arrivalId')) return `/arrival/${id('arrivalId')}`;
  if (data?.['screen'] === 'venue-portal' && id('venueId')) return `/venue-portal/${id('venueId')}`;
  return null;
}

function parse(v: unknown): Record<string, unknown> | null {
  if (typeof v === 'string') {
    try {
      v = JSON.parse(v);
    } catch {
      return null;
    }
  }
  return v && typeof v === 'object' ? (v as Record<string, unknown>) : null;
}
