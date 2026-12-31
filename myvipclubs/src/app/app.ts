import { Component, OnInit, inject } from '@angular/core';
import { Router } from '@angular/router';
import { IonApp, IonRouterOutlet } from '@ionic/angular/standalone';
import { SessionService } from './session.service';

@Component({
  selector: 'app-root',
  standalone: true,
  imports: [IonApp, IonRouterOutlet],
  template: `
    <ion-app>
      <ion-router-outlet></ion-router-outlet>
    </ion-app>
  `,
})
export class App implements OnInit {
  private session = inject(SessionService);
  private router = inject(Router);

  async ngOnInit(): Promise<void> {
    // Opened on a specific screen (e.g. coming back from Stripe)? Stay there.
    const openedOnStart = ['', '#', '#/', '#/login'].includes(location.hash);
    const url = await this.session.restore();
    if (url && openedOnStart) await this.router.navigateByUrl(url);
  }
}
