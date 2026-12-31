import { Injectable, inject } from '@angular/core';
import { ApiService } from './api/api.service';
import { ApiAccount } from './api/api.models';
import { toMember, toVenue } from './api/api.mappers';
import { ArrivalAlertsService } from './native/arrival-alerts.service';
import { PushService } from './native/push.service';
import { VipService } from './vip.service';

/** Starts, restores and ends a real (server-backed) sign-in. */
@Injectable({ providedIn: 'root' })
export class SessionService {
  private api = inject(ApiService);
  private vip = inject(VipService);
  private push = inject(PushService);
  private arrivals = inject(ArrivalAlertsService);

  private restoring: Promise<string | null> | null = null;

  /**
   * Resume the saved sign-in at launch. Runs once; resolves to the screen to
   * open, or null when nobody is signed in.
   */
  restore(): Promise<string | null> {
    return (this.restoring ??= this.tryRestore());
  }

  private async tryRestore(): Promise<string | null> {
    this.push.start();
    const acct = this.api.account();
    if (!acct || !this.api.isLoggedIn()) return null;
    try {
      return await this.begin(acct);
    } catch (err) {
      // Expired sign-in: clear it. Offline: keep it for the next launch.
      if ((err as { status?: number })?.status === 401) await this.end();
      return null;
    }
  }

  /** Load everything the account needs; resolves to the screen to open. */
  async begin(acct: ApiAccount): Promise<string> {
    try {
      this.vip.setVenues((await this.api.venues()).map(toVenue));
    } catch {
      /* keep whatever venues we already have */
    }
    let home = '/tabs/home';
    if (acct.role === 'member') {
      const row = await this.api.me();
      this.vip.setCurrentMember(toMember(row));
      try {
        this.vip.setAccess((await this.api.myVenues()).map((v) => v.id));
      } catch {
        /* the server hasn't been updated yet, or is unreachable */
      }
      void this.arrivals.sync(!!Number(row.arrival_alerts));
    } else if (acct.role === 'admin') {
      home = '/admin';
    } else {
      home = acct.venueId ? `/venue-portal/${acct.venueId}` : '/venue-portal';
    }
    return this.push.signIn(acct.id) ?? home;
  }

  async end(): Promise<void> {
    this.api.logout();
    this.vip.logout();
    await Promise.allSettled([this.push.signOut(), this.arrivals.stopWatching()]);
  }
}
