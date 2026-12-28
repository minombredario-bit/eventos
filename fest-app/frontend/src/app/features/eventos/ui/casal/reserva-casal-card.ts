import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { DatePipe } from '@angular/common';
import { RouterLink } from '@angular/router';
import { ReservaCasal } from '../../data/casal.api';

@Component({
  selector: 'app-reserva-casal-card',
  imports: [DatePipe, RouterLink],
  template: `
    <details class="reservation-card">
      <summary>
        <span class="date-badge"><strong>{{ reserva().fecha | date:'dd' }}</strong><span>{{ reserva().fecha | date:'MMM' }}</span></span>
        <span class="reservation-copy"><span class="reservation-title">Casal reservado <span class="status">Confirmada</span></span><span>{{ reserva().inicio }} – {{ reserva().fin }} · Uso privado</span></span>
        <span class="disclosure" aria-hidden="true">⌄</span>
      </summary>
      <div class="reservation-detail">
        <p>Reserva confirmada del casal. Esta franja no está disponible para otras reservas.</p>
        @if (reserva().entidad) { <p>{{ reserva().entidad }}</p> }
        @if (reserva().propia) { <p>Esta es tu reserva.</p> }
        @if (reserva().solicitante) { <p>Solicitante: {{ reserva().solicitante }}</p> }
        @if (reserva().propia || gestion()) { <a routerLink="/eventos/casal">Consultar solicitudes y gestionar reserva →</a> }
      </div>
    </details>
  `,
  styles: [`
    :host { display:block; min-width:0 }
    .reservation-card { border:1px solid var(--border-strong); border-inline-start:4px solid var(--brand-accent); border-radius:var(--radius-lg); background:var(--surface-soft); overflow:hidden }
    summary { display:flex; gap:.75rem; align-items:center; padding:.9rem; cursor:pointer; list-style:none; min-height:44px }
    summary::-webkit-details-marker { display:none }
    summary:focus-visible, a:focus-visible { outline:2px solid var(--brand-ink); outline-offset:-3px }
    .date-badge { display:grid; text-align:center; color:var(--brand-accent); min-width:2.5rem; text-transform:uppercase; font-size:.7rem; font-weight:800 }
    .date-badge strong { font-family:var(--font-display),serif; font-size:1.55rem; line-height:1.2 }
    .reservation-copy { display:grid; gap:.35rem; flex:1; min-width:0; color:var(--text-secondary); font-size:.84rem }
    .reservation-title { display:flex; flex-wrap:wrap; align-items:center; gap:.4rem; font-size:1rem; color:var(--brand-ink); font-weight:800 }
    .status { background:#eaf5ee; color:#24593b; border:1px solid #a4c9ae; border-radius:.4rem; padding:.2rem .4rem; font-size:.65rem }
    .disclosure { color:var(--brand-accent); font-size:1.2rem }
    .reservation-detail { padding:0 1rem 1rem; border-top:1px solid var(--border-soft); font-size:.85rem; line-height:1.5 }
    p { margin:.75rem 0 0; color:var(--text-secondary) }
    a { display:inline-flex; align-items:center; min-height:44px; margin-top:.5rem; color:var(--brand-accent); font-weight:800 }
  `],
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ReservaCasalCard {
  readonly reserva = input.required<ReservaCasal>();
  readonly gestion = input(false);
}
