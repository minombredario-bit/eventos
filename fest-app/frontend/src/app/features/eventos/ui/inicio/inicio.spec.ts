import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of, throwError } from 'rxjs';
import { AuthService } from '../../../../core/auth/auth';
import { formatDateKey } from '../../../../core/utils/date.utils';
import { CasalApi, ReservaCasal } from '../../data/casal.api';
import { EventSummary } from '../../domain/eventos.models';
import { EventosStore } from '../../store/eventos.store';
import { Inicio } from './inicio';

describe('Inicio con reservas confirmadas', () => {
  const date = formatDateKey(new Date());
  const event: EventSummary = {
    id: 'normal-event', title: 'Comida de la entidad', date, time: '14:00',
    location: 'Plaza', status: 'abierto', description: 'Evento con actividades',
  };
  const approved: ReservaCasal = {
    id: 8, fecha: date, inicio: '18:00', fin: '20:00', estado: 'aprobada',
    propia: false, entidad: null, solicitante: null,
  };
  let api: jasmine.SpyObj<CasalApi>;

  beforeEach(() => {
    api = jasmine.createSpyObj<CasalApi>('CasalApi', ['listar'], { refresh$: of(undefined) });
    api.listar.and.returnValue(of({ admin: false, items: [approved, { ...approved, id: 9, estado: 'pendiente' }] }));
    TestBed.configureTestingModule({
      imports: [Inicio], providers: [
        provideRouter([]), { provide: CasalApi, useValue: api },
        { provide: AuthService, useValue: { userSignal: () => ({ roles: ['ROLE_USER'] }) } },
        { provide: EventosStore, useValue: {
          loadingEventos: signal(false), errorEventos: signal(null),
          upcomingEvents: signal([event]), eventsByDate: signal({ [date]: [event] }),
          loadInitialCalendarWindow: () => of(undefined),
          loadUpcomingCurrentAndNextMonth: () => of(undefined),
        } },
      ],
    });
  });

  it('mantiene eventos normales y añade solo confirmadas sin formulario incrustado', () => {
    const fixture = TestBed.createComponent(Inicio);
    fixture.detectChanges();
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelectorAll('app-event-card').length).toBe(2);
    expect(element.querySelectorAll('app-reserva-casal-card').length).toBe(2);
    expect(element.textContent).not.toContain('Pendiente de aprobación');
    expect(element.querySelector('form')).toBeNull();
    expect(element.querySelector('a[href="/eventos/casal"]')).not.toBeNull();
    const selected = element.querySelector('.grid button[aria-pressed=true]');
    expect(selected?.getAttribute('aria-label')).toContain('casal reservado');
    const disclosure = element.querySelector('app-reserva-casal-card summary') as HTMLElement;
    disclosure.click();
    expect(element.textContent).toContain('Esta franja no está disponible');
  });

  it('un fallo del casal no oculta ni rompe los eventos normales', () => {
    api.listar.and.returnValue(throwError(() => new Error('Desconectado')));
    const fixture = TestBed.createComponent(Inicio);
    fixture.detectChanges();
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelectorAll('app-event-card').length).toBe(2);
    expect(element.querySelectorAll('app-reserva-casal-card').length).toBe(0);
    expect(element.querySelector('[role=alert]')?.textContent).toContain('No se pudieron consultar');
  });
});
