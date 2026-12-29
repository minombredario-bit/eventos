import { ChangeDetectionStrategy, Component, inject, input, output } from '@angular/core';
import { NavigationMenuService } from '../app-navigation/navigation-menu.service';

@Component({
  selector: 'app-mobile-header',
  standalone: true,
  templateUrl: './mobile-header.html',
  styleUrl: './mobile-header.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class MobileHeader {
  readonly lopdMode = input(false);

  private readonly navigationMenu = inject(NavigationMenuService);
  readonly title = input.required<string>();
  readonly subtitle = input('');
  readonly showBack = input(false);
  readonly backLabel = input('Atrás');
  readonly actionType = input<'default' | 'logout' | ''>('');
  readonly actionLabel = input('');
  readonly actionAriaLabel = input('Acción de cabecera');

  readonly backPressed = output<void>();
  readonly actionPressed = output<void>();
  protected onBack(): void {
    this.backPressed.emit();
  }

  protected onAction(): void {
    this.actionPressed.emit();
  }

  protected toggleNavigation(): void {
    this.navigationMenu.toggle();
  }

  protected isNavigationOpen(): boolean {
    return this.navigationMenu.isOpen();
  }

  protected isLogoutAction(): boolean {
    return this.actionType() === 'logout' || this.actionLabel().trim().toLowerCase() === 'salir';
  }
}
