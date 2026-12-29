import { ChangeDetectionStrategy, Component, inject, input, output } from '@angular/core';
import { Router } from '@angular/router';
import { AuthService } from '../../../../core/auth/auth';
import { MobileHeader } from '../../../shared/components/mobile-header/mobile-header';

@Component({
  selector: 'app-finance-page',
  imports: [MobileHeader],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `
    <section class="screen">
      <app-mobile-header
        [title]="title()"
        [showBack]="showBack()"
        [backLabel]="backLabel()"
        (backPressed)="backPressed.emit()"
        actionType="logout"
        (actionPressed)="logout()"
      />
      <div class="content"><ng-content /></div>
    </section>
  `,
  styles: `
    .content {
      grid-template-columns: minmax(0, 1fr);
      padding-bottom: calc(var(--app-bottom-clearance, 0px) + 1.25rem);
      color: var(--text-primary);
    }
  `,
})
export class FinancePage {
  private readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  readonly title = input.required<string>();
  readonly showBack = input(false);
  readonly backLabel = input('Atrás');
  readonly backPressed = output<void>();

  protected logout(): void {
    this.auth.logout();
    void this.router.navigateByUrl('/auth/login');
  }
}
