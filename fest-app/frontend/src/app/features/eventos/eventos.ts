import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { NavigationEnd, Router, RouterOutlet } from '@angular/router';
import { filter, map, startWith } from 'rxjs';
import { AppNavigation } from '../shared/components/app-navigation/app-navigation';
import { NavItem } from './domain/eventos.models';

@Component({
  selector: 'app-eventos',
  standalone: true,
  imports: [RouterOutlet, AppNavigation],
  templateUrl: './eventos.html',
  styleUrl: './eventos.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class Eventos {
  private readonly router = inject(Router);
  private readonly currentUrl = toSignal(
    this.router.events.pipe(
      filter((event): event is NavigationEnd => event instanceof NavigationEnd),
      map(() => this.router.url),
      startWith(this.router.url),
    ),
    { initialValue: this.router.url },
  );

  private readonly currentEventId = computed(() => {
    const pathOnly = this.currentUrl().split('?')[0] ?? this.currentUrl();
    const match = pathOnly.match(/^\/eventos\/([^/]+)\/(detalle|actividades|credencial)$/);
    return match?.[1] ?? null;
  });

  protected readonly navItems = computed<NavItem[]>(() => {
    const eventId = this.currentEventId();
    const baseItems: NavItem[] = [
      { key: 'inicio',     label: 'Inicio',     icon: '🏠',  route: '/eventos/inicio' },
      { key: 'eventos',    label: 'Eventos',     icon: '🎫',  route: '/eventos/inscripciones' },
    ];

    if (eventId) {
      baseItems.push({ key: 'credencial', label: 'Credencial', icon: '🎟️', route: `/eventos/${eventId}/credencial` });
    }

    return baseItems;
  });
}
