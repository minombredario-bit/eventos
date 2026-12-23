import { Component, computed, DestroyRef, inject, input, output, signal } from '@angular/core';
import { DatePipe, NgTemplateOutlet } from '@angular/common';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { finalize, Observable } from 'rxjs';
import { AccionCasal, CasalApi, ReservaCasal } from '../../data/casal.api';

@Component({
  selector: 'app-casal',
  imports: [ReactiveFormsModule, DatePipe, NgTemplateOutlet],
  templateUrl: './casal.html',
  styles: [`
    :host { display:grid; gap:.65rem; border-top:1px solid var(--border-strong); padding-top:.85rem }
    p, h3 { margin:0 }
    p, label { font-size:.9rem }
    summary { cursor:pointer; padding:.75rem 0; font-weight:700; color:var(--brand-primary) }
    form, .acciones { display:flex; flex-wrap:wrap; gap:.6rem; align-items:end }
    label { display:grid; gap:.25rem; flex:1; min-width:6rem }
    button, input { min-height:44px; border:1px solid var(--border-strong); border-radius:.7rem; padding:.5rem .8rem; background:transparent; color:inherit; font:inherit }
    button { cursor:pointer; font-weight:600 }
    button:first-of-type { background:var(--brand-primary); color:white }
    button:disabled { opacity:.55 }
    article { display:grid; gap:.45rem; border-left:3px solid var(--brand-primary); padding:.5rem .8rem }
    [role=alert] { color:#b42318 }
  `],
})
export class Casal {
  private readonly api = inject(CasalApi);
  private readonly destroyRef = inject(DestroyRef);
  readonly fecha = input.required<string>();
  readonly fechas = output<string[]>();
  readonly items = signal<ReservaCasal[]>([]);
  readonly delDia = computed(() => this.items().filter(r => r.fecha === this.fecha()));
  readonly pendientes = computed(() => this.items().filter(r => r.estado === 'pendiente' && r.fecha !== this.fecha()));
  readonly admin = signal(false);
  readonly loading = signal(false);
  readonly updating = signal(false);
  readonly errorMessage = signal('');
  readonly successMessage = signal('');
  readonly form = inject(FormBuilder).nonNullable.group({
    inicio: ['', Validators.required],
    fin: ['', Validators.required],
  });

  constructor() {
    this.cargar();
  }

  cargar() {
    this.loading.set(true);
    this.errorMessage.set('');
    this.api.listar().pipe(
      finalize(() => this.loading.set(false)),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe({
      next: data => {
        this.admin.set(data.admin);
        this.items.set(data.items);
        this.fechas.emit(data.items.filter(r => ['aprobada', 'pendiente'].includes(r.estado)).map(r => r.fecha));
      },
      error: () => this.errorMessage.set('No se han podido consultar las reservas del casal.'),
    });
  }

  solicitar() {
    const { inicio, fin } = this.form.getRawValue();
    if (this.form.invalid || inicio >= fin) {
      this.errorMessage.set('Indica una hora de fin posterior al inicio.');
      return;
    }
    this.guardar(this.api.solicitar({ fecha: this.fecha(), inicio, fin }), 'Solicitud enviada para su aprobación.');
  }

  resolver(id: number, accion: AccionCasal) {
    if (accion === 'cancelar' && !confirm('¿Cancelar esta reserva del casal?')) return;
    this.guardar(this.api.resolver(id, accion), 'Reserva actualizada.');
  }

  private guardar(peticion: Observable<void>, mensaje: string) {
    if (this.updating() || this.loading()) return;
    this.updating.set(true);
    this.errorMessage.set('');
    this.successMessage.set('');
    peticion.pipe(
      finalize(() => this.updating.set(false)),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe({
      next: () => {
        this.successMessage.set(mensaje);
        this.form.reset();
        this.cargar();
      },
      error: err => this.errorMessage.set(err.error?.message || 'No se pudo guardar la reserva.'),
    });
  }
}
