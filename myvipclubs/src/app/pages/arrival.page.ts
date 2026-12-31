import { Component, Input, computed, inject, signal } from '@angular/core';
import {
  IonBackButton,
  IonButtons,
  IonContent,
  IonHeader,
  IonIcon,
  IonTitle,
  IonToolbar,
} from '@ionic/angular/standalone';
import { ApiArrivalCard } from '../api/api.models';
import { ApiService } from '../api/api.service';
import { TierBadgeComponent } from '../components/tier-badge.component';
import { VipService } from '../vip.service';

const PREFERENCES: Array<[key: string, label: string, icon: string]> = [
  ['dietary', 'Dietary / allergies', 'shield-checkmark-outline'],
  ['beverages', 'Beverages', 'wine-outline'],
  ['spirits', 'Wine / spirits', 'sparkles-outline'],
  ['food', 'Food', 'restaurant-outline'],
  ['seating', 'Seating', 'location-outline'],
  ['atmosphere', 'Atmosphere', 'sparkles-outline'],
  ['music', 'Music', 'musical-notes-outline'],
  ['smoking', 'Smoking / cigar', 'flash-outline'],
  ['hospitality', 'Notes', 'ribbon-outline'],
];

/** The venue team's view of one real arriving VIP. Opened from the push. */
@Component({
  selector: 'app-arrival',
  standalone: true,
  imports: [
    IonBackButton,
    IonButtons,
    IonContent,
    IonHeader,
    IonIcon,
    IonTitle,
    IonToolbar,
    TierBadgeComponent,
  ],
  template: `
    <ion-header class="ion-no-border">
      <ion-toolbar>
        <ion-buttons slot="start">
          <ion-back-button [defaultHref]="backHref()"></ion-back-button>
        </ion-buttons>
        <ion-title>{{ card()?.venueName || 'VIP arrival' }}</ion-title>
      </ion-toolbar>
    </ion-header>

    <ion-content [fullscreen]="true">
      <div class="page">
        @if (card(); as c) {
          <p class="status" [class.done]="c.welcomed">
            {{ c.welcomed ? 'Guest welcomed' : c.kind === 'arrived' ? 'VIP is here' : 'VIP nearby' }}
            · {{ c.minutesAgo < 1 ? 'just now' : c.minutesAgo + ' min ago' }}
          </p>
          <div class="who">
            @if (c.photoUrl) {
              <img [src]="c.photoUrl" alt="" />
            } @else {
              <ion-icon name="person-circle-outline"></ion-icon>
            }
            <div>
              <h1>{{ c.name }}</h1>
              @if (tier(); as t) { <app-tier-badge [tier]="t"></app-tier-badge> }
            </div>
          </div>

          @if (preferences().length) {
            <h2>How to take care of {{ c.name }}</h2>
            <div class="prefs">
              @for (p of preferences(); track p.label) {
                <div class="pref">
                  <ion-icon [name]="p.icon"></ion-icon>
                  <span><em>{{ p.label }}</em>{{ p.value }}</span>
                </div>
              }
            </div>
          } @else {
            <p class="note">
              {{ c.sharing ? 'This member hasn’t added preferences yet.' : 'This member keeps their preferences private.' }}
            </p>
          }

          @if (!c.welcomed) {
            <button class="welcome" (click)="welcome()" [disabled]="busy()">
              <ion-icon name="checkmark-outline"></ion-icon> Welcome {{ c.name }}
            </button>
          }
        }
        @if (error()) {
          <p class="note" role="alert">{{ error() }}</p>
          @if (!card()) { <button class="welcome" (click)="load()">Try again</button> }
        }
      </div>
    </ion-content>
  `,
  styles: [
    `
      .page { padding: 16px 18px 32px; max-width: 560px; margin: 0 auto; }
      .status { margin: 0 0 14px; padding: 10px; text-align: center; border-radius: 12px; font-weight: 700; font-size: 14px; background: var(--vip-gold-tint); color: var(--vip-gold); }
      .status.done { background: rgba(111, 209, 143, 0.14); color: #6fd18f; }
      .who { display: flex; align-items: center; gap: 16px; padding: 18px; border-radius: 20px; background: var(--vip-surface); border: 1px solid var(--vip-border); }
      .who img { width: 72px; height: 72px; border-radius: 50%; object-fit: cover; }
      .who > ion-icon { font-size: 72px; color: var(--vip-muted); }
      h1 { margin: 0 0 8px; font-size: 23px; font-weight: 800; color: #fff; overflow-wrap: anywhere; }
      h2 { margin: 24px 2px 10px; font-size: 15px; font-weight: 700; color: var(--vip-muted); }
      .prefs { border-radius: 18px; background: var(--vip-surface); border: 1px solid var(--vip-border); }
      .pref { display: flex; gap: 14px; padding: 13px 16px; color: #fff; font-size: 15px; }
      .pref + .pref { border-top: 1px solid var(--vip-border); }
      .pref ion-icon { flex: none; font-size: 20px; color: var(--vip-gold); margin-top: 2px; }
      .pref em { display: block; font-style: normal; font-size: 12.5px; color: var(--vip-muted); }
      .note { color: var(--vip-muted); text-align: center; margin: 22px 0; }
      .welcome { width: 100%; margin-top: 20px; border: none; border-radius: 16px; padding: 16px; font-weight: 800; font-size: 16px; display: flex; align-items: center; justify-content: center; gap: 8px; background: var(--vip-gold); color: #14131b; }
      .welcome:disabled { opacity: 0.6; }
    `,
  ],
})
export class ArrivalPage {
  private api = inject(ApiService);
  private vip = inject(VipService);

  private arrivalId = '';
  card = signal<ApiArrivalCard | null>(null);
  error = signal('');
  busy = signal(false);

  @Input() set id(value: string) {
    this.arrivalId = value;
    this.card.set(null);
    void this.load();
  }

  tier = computed(() => this.vip.tierById(this.card()?.tier ?? ''));
  backHref = computed(() => {
    const v = this.card()?.venueId;
    return v ? `/venue-portal/${v}` : '/venue-portal';
  });
  preferences = computed(() => {
    const p = this.card()?.preferences ?? {};
    return PREFERENCES.filter(([key]) => p[key]).map(([key, label, icon]) => ({
      label,
      icon,
      value: p[key],
    }));
  });

  load(): Promise<void> {
    return this.run(() => this.api.arrival(this.arrivalId));
  }

  welcome(): Promise<void> {
    return this.run(() => this.api.welcome(this.arrivalId));
  }

  private async run(request: () => Promise<ApiArrivalCard>): Promise<void> {
    this.busy.set(true);
    this.error.set('');
    try {
      this.card.set(await request());
    } catch (e) {
      const status = (e as { status?: number })?.status;
      this.error.set(
        status === 401
          ? 'Please sign in again to see this arrival.'
          : status === 403 || status === 404
            ? 'This arrival isn’t available to your account.'
            : 'Couldn’t reach the server. Check your connection and try again.',
      );
    } finally {
      this.busy.set(false);
    }
  }
}
