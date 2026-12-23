import { effectiveRoles } from './roles';
// ═══════════════════════════════════════════════════════════════════
// src/app/core/auth/contable-guard.ts
//
// Sigue el mismo patrón que admin-route-access.guard.ts del proyecto.
// Protege las rutas /admin/pagos y /admin/resumen-economico.
// ═══════════════════════════════════════════════════════════════════

import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { AuthStore } from './auth-store';


export const contableGuard: CanActivateFn = () => {
  const authStore = inject(AuthStore);
  const router    = inject(Router);

  const roles     = authStore.user()?.roles ?? [];
  const canAccess = hasContableRole(roles);

  if (canAccess) return true;

  return router.createUrlTree(['/eventos/inicio']);
};

/** Helper para usar en templates: ocultar/mostrar elementos de contabilidad */
export function hasContableRole(roles: string[]): boolean {
  return effectiveRoles(roles).includes('ROLE_CONTABLE');
}

export function canManagePayments(roles: string[]): boolean {
  return effectiveRoles(roles).includes('ROLE_ADMIN_ENTIDAD');
}
