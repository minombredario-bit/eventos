import { AfterViewInit, ChangeDetectionStrategy, Component, computed, DestroyRef, ElementRef, inject, signal, ViewChild } from '@angular/core';
import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { RouterLink } from '@angular/router';
import { takeUntilDestroyed, toSignal } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { catchError, combineLatest, distinctUntilChanged, EMPTY, finalize, startWith, switchMap } from 'rxjs';
import { AccionCasal, CasalApi, DisponibilidadCasal, FranjaCasal, ReservaCasal } from '../../data/casal.api';
import { MobileHeader } from '../../../shared/components/mobile-header/mobile-header';

function madridNow(date = new Date()): string {
  const fecha = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Madrid' }).format(date);
  const hora = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Europe/Madrid', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).format(date);
  return `${fecha} ${hora}`;
}

@Component({
  selector: 'app-casal',
  imports: [ReactiveFormsModule, DatePipe, RouterLink, MobileHeader],
  templateUrl: './casal.html',
  styleUrl: './casal.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class Casal implements AfterViewInit {
  private readonly api = inject(CasalApi);
  private readonly destroyRef = inject(DestroyRef);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  readonly items = signal<ReservaCasal[]>([]);
  readonly admin = signal(false);
  readonly loading = signal(true);
  readonly updating = signal(false);
  readonly errorMessage = signal('');
  readonly listError = signal('');
  readonly successMessage = signal('');
  readonly availability = signal<DisponibilidadCasal | null>(null);
  readonly availabilityLoading = signal(false);
  readonly availabilityError = signal('');
  readonly now = signal(madridNow());
  readonly minDate = computed(() => this.now().slice(0, 10));
  readonly view = signal<'propias' | 'gestion'>('propias');
  readonly confirming = signal<{ reserva: ReservaCasal; accion: AccionCasal } | null>(null);
  @ViewChild('requestsPanel') private requestsPanel?: ElementRef<HTMLElement>;
  readonly form = inject(FormBuilder).nonNullable.group({
    fecha: ['', Validators.required],
    inicio: ['', [Validators.required, Validators.pattern(/^([01]\d|2[0-3]):[0-5]\d$/)]],
    fin: ['', [Validators.required, Validators.pattern(/^([01]\d|2[0-3]):[0-5]\d$/)]],
  });
  private readonly values = toSignal(this.form.valueChanges, { initialValue: this.form.getRawValue() });
  readonly visibleItems = computed(() => this.items()
    .filter(r => this.view() === 'gestion' || r.propia)
    .sort((a, b) => {
      if (this.view() === 'gestion' && (a.estado === 'pendiente') !== (b.estado === 'pendiente')) {
        return a.estado === 'pendiente' ? -1 : 1;
      }
      return b.fecha.localeCompare(a.fecha) || a.inicio.localeCompare(b.inicio);
    }));
  readonly pendingCount = computed(() => this.items().filter(r => r.estado === 'pendiente').length);
  readonly statusLabels: Record<ReservaCasal['estado'], string> = {
    pendiente: 'Pendiente de aprobación', aprobada: 'Confirmada', rechazada: 'Rechazada', cancelada: 'Cancelada',
  };
  readonly selectionIssue = computed(() => {
    const { fecha, inicio, fin } = this.values();
    if (!fecha || !inicio || !fin) return '';
    if (this.form.invalid || inicio >= fin) return 'La hora de fin debe ser posterior al inicio, en el mismo día.';
    if (`${fecha} ${inicio}` <= this.now()) return 'Elige una fecha y una hora de inicio futuras.';
    const data = this.availability();
    if (!data || data.fecha !== fecha) return '';
    if (data.ocupadas.some(r => this.overlaps(r, inicio, fin))) return 'Este horario coincide con una reserva confirmada. Elige otra franja.';
    if (data.pendientesPropias.some(r => this.overlaps(r, inicio, fin))) return 'Ya tienes una solicitud pendiente en este horario.';
    return '';
  });
  readonly canSubmit = computed(() => {
    const values = this.values();
    return !!(values.fecha && values.inicio && values.fin && !this.selectionIssue()
      && this.availability()?.fecha === values.fecha
      && !this.availabilityError() && !this.updating());
  });
  readonly freeSlots = computed<FranjaCasal[]>(() => {
    const data = this.availability();
    if (!data) return [];
    const nextMinute = madridNow(new Date(Date.parse(data.ahora) + 60_000));
    if (data.fecha === this.minDate() && nextMinute.slice(0, 10) !== data.fecha) return [];
    let inicio = data.fecha === this.minDate() ? nextMinute.slice(11) : '00:00';
    const result: FranjaCasal[] = [];
    const blocks = [...data.ocupadas, ...data.pendientesPropias].sort((a, b) => a.inicio.localeCompare(b.inicio));
    for (const block of blocks) {
      if (block.inicio > inicio) result.push({ inicio, fin: block.inicio });
      if (block.fin > inicio) inicio = block.fin;
    }
    if (inicio < '23:59' && data.fecha >= this.minDate()) result.push({ inicio, fin: '23:59' });
    return data.fecha < this.minDate() ? [] : result;
  });

  constructor() {
    this.api.refresh$.pipe(
      switchMap(() => this.api.listar('solicitudes').pipe(
        catchError(() => {
          this.listError.set('No se han podido consultar las solicitudes. Volveremos a intentarlo automáticamente.');
          this.items.set([]);
          return EMPTY;
        }),
        finalize(() => this.loading.set(false)),
      )),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe(data => {
      this.listError.set('');
      this.admin.set(data.admin);
      this.items.set(data.items);
    });

    combineLatest([
      this.form.controls.fecha.valueChanges.pipe(startWith(''), distinctUntilChanged()),
      this.api.refresh$,
    ]).pipe(
      switchMap(([fecha]) => {
        if (this.availability()?.fecha !== fecha) this.availability.set(null);
        this.availabilityError.set('');
        this.now.set(madridNow());
        if (!/^\d{4}-\d{2}-\d{2}$/.test(fecha)) return EMPTY;
        this.availabilityLoading.set(true);
        return this.api.disponibilidad(fecha).pipe(
          catchError(() => {
            this.availability.set(null);
            this.availabilityError.set('No se pudo comprobar la disponibilidad. Lo intentaremos de nuevo automáticamente.');
            return EMPTY;
          }),
          finalize(() => this.availabilityLoading.set(false)),
        );
      }),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe(data => {
      this.now.set(madridNow(new Date(data.ahora)));
      this.availability.set(data);
    });
  }

  ngAfterViewInit(): void {
    this.host.nativeElement.closest('.eventos-shell')?.scrollTo({ top: 0, behavior: 'auto' });
  }

  showRequests(): void {
    this.view.set(this.admin() ? 'gestion' : 'propias');
    const panel = this.requestsPanel?.nativeElement;
    panel?.focus({ preventScroll: true });
    panel?.scrollIntoView({
      block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth',
    });
  }

  solicitar(): void {
    this.form.markAllAsTouched();
    if (!this.canSubmit()) return;
    this.updating.set(true);
    this.errorMessage.set('');
    this.successMessage.set('');
    this.api.solicitar(this.form.getRawValue()).pipe(
      finalize(() => this.updating.set(false)),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe({
      next: () => {
        this.form.controls.inicio.reset();
        this.form.controls.fin.reset();
        this.successMessage.set('Solicitud enviada. La entidad debe aprobarla antes de que tu reserva quede confirmada.');
      },
      error: (err: unknown) => {
        this.errorMessage.set(this.errorText(err));
        if (err instanceof HttpErrorResponse && err.status === 409) this.refreshAvailability();
      },
    });
  }

  confirmar(reserva: ReservaCasal, accion: AccionCasal): void {
    this.confirming.set({ reserva, accion });
  }

  selectSlot(slot: FranjaCasal): void {
    this.form.patchValue(slot);
  }

  dismissConfirmation(): void {
    const id = this.confirming()?.reserva.id;
    this.confirming.set(null);
    if (id !== undefined) this.focusCard(id);
  }

  resolver(): void {
    const action = this.confirming();
    if (!action || this.updating()) return;
    this.updating.set(true);
    this.errorMessage.set('');
    this.successMessage.set('');
    this.api.resolver(action.reserva.id, action.accion).pipe(
      finalize(() => this.updating.set(false)),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe({
      next: () => {
        this.confirming.set(null);
        this.focusCard(action.reserva.id);
        this.successMessage.set('Solicitud actualizada. La disponibilidad y el calendario reflejan el nuevo estado.');
      },
      error: (err: unknown) => {
        this.confirming.set(null);
        this.focusCard(action.reserva.id);
        this.errorMessage.set(this.errorText(err));
        if (err instanceof HttpErrorResponse && err.status === 409) this.refreshAvailability();
      },
    });
  }

  canApprove(reserva: ReservaCasal): boolean {
    return this.admin() && reserva.estado === 'pendiente' && `${reserva.fecha} ${reserva.inicio}` > this.now();
  }

  private focusCard(id: number): void {
    this.host.nativeElement.querySelector<HTMLElement>('#casal-reserva-' + id)?.focus();
  }

  private refreshAvailability(): void {
    this.api.actualizar();
  }

  private overlaps(franja: FranjaCasal, inicio: string, fin: string): boolean {
    return franja.inicio < fin && inicio < franja.fin;
  }

  private errorText(error: unknown): string {
    return error instanceof HttpErrorResponse && typeof error.error?.message === 'string'
      ? error.error.message : 'No se pudo guardar la solicitud. Comprueba tu conexión e inténtalo de nuevo.';
  }
}
