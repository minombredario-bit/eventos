import { Routes } from '@angular/router';
import { adminGuard, authGuard, fullAdminGuard } from './core/auth/auth-guard';
import { contableGuard } from './core/auth/contable-guard';

export const routes: Routes = [
  {
    path: 'auth/login',
    loadComponent: () =>
      import('./auth/login/login').then((m) => m.Login),
  },
  {
    path: 'auth/forgot-password',
    loadComponent: () =>
      import('./auth/forgot-password/forgot-password').then((m) => m.ForgotPassword),
  },
  {
    path: 'auth/reset-password',
    loadComponent: () =>
      import('./auth/reset-password/reset-password').then((m) => m.ResetPassword),
  },
  {
    path: 'lopd',
    canActivate: [authGuard],
    loadComponent: () =>
      import('./lopd/lopd.component').then((m) => m.LopdComponent),
  },
  {
    path: 'auth/cambiar-password',
    canActivate: [authGuard],
    loadComponent: () =>
      import('./auth/password-change/password-change').then((m) => m.PasswordChange),
  },
  {
    path: 'login',
    pathMatch: 'full',
    redirectTo: 'auth/login',
  },

  /* =====================================
     EVENTOS
  ===================================== */
  {
    path: 'eventos',
    canActivate: [authGuard],
    loadComponent: () =>
      import('./features/eventos/eventos').then((m) => m.Eventos),
    children: [
      {
        path: '',
        pathMatch: 'full',
        redirectTo: 'inicio',
      },
      {
        path: 'inicio',
        loadComponent: () =>
          import('./features/eventos/ui/inicio/inicio').then((m) => m.Inicio),
      },
      {
        path: 'casal',
        loadComponent: () =>
          import('./features/eventos/ui/casal/casal').then((m) => m.Casal),
      },
      {
        path: 'inscripciones',
        loadComponent: () =>
          import('./features/eventos/ui/inscripciones/inscripciones').then((m) => m.Inscripciones),
      },
      {
        path: 'perfil',
        loadComponent: () =>
          import('./features/eventos/ui/perfil/perfil').then((m) => m.Perfil),
      },
      {
        path: 'seguridad',
        loadComponent: () =>
          import('./features/settings/biometric-settings/biometric-settings').then((m) => m.BiometricSettings),
      },
      {
        path: 'mi-cuota',
        loadComponent: () =>
          import('./features/pagos/ui/usuario/mi-cuota/mi-cuota').then((m) => m.MiCuota),
      },
      {
        path: 'mis-pagos',
        loadComponent: () =>
          import('./features/pagos/ui/usuario/mis-pagos/mis-pagos').then((m) => m.MisPagos),
      },
      {
        path: 'pago-resultado',
        loadComponent: () =>
          import('./features/pagos/ui/usuario/payment-result/payment-result').then((m) => m.PaymentResult),
      },
      {
        path: 'checkout-cuota',
        loadComponent: () =>
          import('./features/pagos/ui/usuario/checkout-cuota/checkout-cuota').then((m) => m.CheckoutCuota),
      },
      {
        path: 'inscripcion/:inscripcionId/pago',
        loadComponent: () =>
          import('./features/pagos/ui/usuario/checkout-actividad/checkout-actividad').then((m) => m.CheckoutActividad),
      },
      {
        path: ':id/detalle',
        loadComponent: () =>
          import('./features/eventos/ui/detalle/detalle').then((m) => m.Detalle),
      },
      {
        path: ':id/actividades',
        loadComponent: () =>
          import('./features/eventos/ui/actividades/actividades').then((m) => m.Actividades),
      },
      {
        path: ':id/apuntados',
        loadComponent: () =>
          import('./features/eventos/ui/apuntados/apuntados').then((m) => m.Apuntados),
      },
      {
        path: ':id/credencial',
        loadComponent: () =>
          import('./features/eventos/ui/credencial/credencial').then((m) => m.Credencial),
      },
      {
        path: ':id/pago',
        loadComponent: () =>
          import('./features/eventos/ui/pago/pago').then((m) => m.Pago),
      },
    ],
  },

  /* =====================================
     ADMIN
  ===================================== */
  {
    path: 'admin',
    canActivate: [authGuard, adminGuard],
    loadComponent: () =>
      import('./features/admin/admin-shell').then((m) => m.AdminShell),
    children: [
      {
        path: '',
        pathMatch: 'full',
        redirectTo: 'eventos',
      },
      {
        path: 'dashboard',
        canActivate: [fullAdminGuard],
        loadComponent: () =>
          import('./features/admin/ui/dashboard/dashboard').then((m) => m.AdminDashboard),
      },
      {
        path: 'pagos',
        canActivate: [contableGuard],
        loadComponent: () =>
          import('./features/pagos/ui/contable/listado-pagos/listado-pagos').then((m) => m.ListadoPagos),
      },
      {
        path: 'pagos/resumen',
        pathMatch: 'full',
        redirectTo: 'resumen-economico',
      },
      {
        path: 'pagos/impagadas',
        canActivate: [contableGuard],
        loadComponent: () =>
          import('./features/pagos/ui/contable/suscripciones-impagadas/suscripciones-impagadas')
            .then((m) => m.SuscripcionesImpagadas),
      },
      {
        path: 'pagos/:id',
        canActivate: [contableGuard],
        loadComponent: () =>
          import('./features/pagos/ui/contable/detalle-pago/detalle-pago').then((m) => m.DetallePago),
      },
      {
        path: 'resumen-economico',
        canActivate: [contableGuard],
        loadComponent: () =>
          import('./features/pagos/ui/contable/resumen-economico/resumen-economico').then((m) => m.ResumenEconomico),
      },
      {
        path: 'eventos',
        canActivate: [fullAdminGuard],
        loadComponent: () =>
          import('./features/admin/ui/eventos/eventos').then((m) => m.AdminEventos),
      },
      {
        path: 'eventos/crear',
        canActivate: [fullAdminGuard],
        loadComponent: () =>
          import('./features/admin/ui/evento-form/evento-form').then((m) => m.AdminEventoForm),
      },
      {
        path: 'eventos/:id',
        canActivate: [fullAdminGuard],
        loadComponent: () =>
          import('./features/admin/ui/evento-form/evento-form').then((m) => m.AdminEventoForm),
      },
      {
        path: 'entidad',
        canActivate: [fullAdminGuard],
        loadComponent: () =>
          import('./features/admin/ui/entidad/entidad-form').then((m) => m.AdminEntidadForm),
      },
      {
        path: 'censo-usuarios',
        canActivate: [fullAdminGuard],
        loadComponent: () =>
          import('./features/admin/ui/censo-usuarios/censo-usuarios').then((m) => m.AdminCensoUsuarios),
      },
      {
        path: 'usuarios/crear',
        canActivate: [fullAdminGuard],
        loadComponent: () =>
          import('./features/admin/ui/usuario/usuario-form').then((m) => m.AdminUsuarioForm),
      },
      {
        path: 'usuarios/:id',
        canActivate: [fullAdminGuard],
        loadComponent: () =>
          import('./features/admin/ui/usuario/usuario-form').then((m) => m.AdminUsuarioForm),
      },
    ],
  },

  {
    path: '',
    pathMatch: 'full',
    redirectTo: 'eventos',
  },
  {
    path: '**',
    redirectTo: 'eventos',
  },
];
