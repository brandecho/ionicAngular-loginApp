import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { SessionService } from './session.service';
import { VipService } from './vip.service';

export const authGuard: CanActivateFn = async () => {
  const vip = inject(VipService);
  const router = inject(Router);
  const session = inject(SessionService);
  if (vip.isAuthenticated()) return true;
  await session.restore();
  return vip.isAuthenticated() || router.createUrlTree(['/login']);
};
