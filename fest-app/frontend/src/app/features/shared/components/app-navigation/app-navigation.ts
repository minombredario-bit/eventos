import { ChangeDetectionStrategy, Component, HostListener, computed, inject, input } from '@angular/core';
import { RouterLink, RouterLinkActive } from '@angular/router';
import { AuthService } from '../../../../core/auth/auth';
import { AuthStore } from '../../../../core/auth/auth-store';
import type { NavItem } from '../../../eventos/domain/eventos.models';
import { NavigationMenuService } from './navigation-menu.service';

@Component({
  selector: 'app-navigation',
  standalone: true,
  imports: [RouterLink, RouterLinkActive],
  templateUrl: './app-navigation.html',
  styleUrl: './app-navigation.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AppNavigation {
  private readonly authService = inject(AuthService);
  private readonly authStore = inject(AuthStore);
  private readonly navigationMenu = inject(NavigationMenuService);

  readonly items = input.required<NavItem[]>();
  readonly adminView = input(false);

  protected readonly isOpen = this.navigationMenu.isOpen;
  protected readonly userName = computed(() => {
    const user = this.authStore.user();
    const name = [user?.nombre, user?.apellidos].filter(Boolean).join(' ').trim();
    return name || user?.email || 'Mi cuenta';
  });
  protected readonly userInitial = computed(() => this.userName().charAt(0).toUpperCase() || 'U');
  protected readonly canOpenAdmin = computed(() => {
    const roles = this.authStore.user()?.roles ?? [];
    return roles.some((role) => [
      'ROLE_ADMIN_ENTIDAD',
      'ROLE_SUPERADMIN',
      'ROLE_EVENTO',
      'ROLE_CONTABLE',
      'ROLE_ADMIN',
    ].includes(role));
  });
  protected readonly viewSwitchLabel = computed(() =>
    this.adminView() ? 'Vista de usuario' : 'Administración',
  );
  protected readonly viewSwitchRoute = computed(() => {
    if (this.adminView()) return '/eventos/inicio';

    const roles = this.authStore.user()?.roles ?? [];
    if (roles.includes('ROLE_CONTABLE') && !roles.includes('ROLE_ADMIN_ENTIDAD')) {
      return '/admin/pagos';
    }

    const isFullAdmin = roles.some((role) =>
      ['ROLE_ADMIN', 'ROLE_ADMIN_ENTIDAD', 'ROLE_SUPERADMIN'].includes(role),
    );
    return isFullAdmin ? '/admin/dashboard' : '/admin/eventos';
  });

  protected close(): void {
    this.navigationMenu.close();
  }

  protected logout(): void {
    this.close();
    this.authService.logout();
  }

  @HostListener('document:keydown.escape')
  protected onEscape(): void {
    this.close();
  }
}
