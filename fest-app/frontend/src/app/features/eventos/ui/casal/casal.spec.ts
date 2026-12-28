import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { HttpErrorResponse } from '@angular/common/http';
import { of, Subject, throwError } from 'rxjs';
import { AuthService } from '../../../../core/auth/auth';
import { CasalApi, DisponibilidadCasal, ReservaCasal } from '../../data/casal.api';
import { Casal } from './casal';

describe('Reservas del casal', () => {
  let fixture: ComponentFixture<Casal>;
  let component: Casal;
  let api: jasmine.SpyObj<CasalApi>;
  let refresh: Subject<void>;
  const availability: DisponibilidadCasal = {
    fecha: '2099-03-19', ahora: '2026-12-23T12:00:00+01:00',
    ocupadas: [{ inicio: '12:00', fin: '14:00' }],
    pendientesPropias: [{ inicio: '17:00', fin: '18:00' }],
  };
  const own: ReservaCasal = {
    id: 1, fecha: '2099-03-19', inicio: '17:00', fin: '18:00',
    estado: 'pendiente', propia: true, entidad: null, solicitante: null,
  };

  beforeEach(() => {
    refresh = new Subject<void>();
    api = jasmine.createSpyObj<CasalApi>('CasalApi', ['listar', 'disponibilidad', 'solicitar', 'resolver', 'actualizar'], { refresh$: refresh });
    api.listar.and.returnValue(of({ admin: false, items: [own] }));
    api.disponibilidad.and.returnValue(of(availability));
    api.solicitar.and.returnValue(of(undefined));
    api.resolver.and.returnValue(of(undefined));
    TestBed.configureTestingModule({
      imports: [Casal],
      providers: [provideRouter([]), { provide: CasalApi, useValue: api }, {
        provide: AuthService, useValue: { userSignal: () => ({ roles: ['ROLE_USER'] }) },
      }],
    });
    fixture = TestBed.createComponent(Casal);
    component = fixture.componentInstance;
    refresh.next();
    fixture.detectChanges();
  });

  it('permite solicitar una fecha futura independiente, tras consultar disponibilidad', () => {
    expect(component.form.controls.fecha.value).toBe('');
    component.form.setValue({ fecha: '2099-03-19', inicio: '14:00', fin: '16:00' });
    expect(api.disponibilidad).toHaveBeenCalledWith('2099-03-19');
    expect(component.canSubmit()).toBeTrue();
    component.solicitar();
    expect(api.solicitar).toHaveBeenCalledOnceWith({ fecha: '2099-03-19', inicio: '14:00', fin: '16:00' });
    expect(component.successMessage()).toContain('debe aprobarla');
    expect(component.form.controls.fecha.value).toBe('2099-03-19');
  });

  it('bloquea confirmadas y duplicadas propias, pero permite franjas contiguas', () => {
    component.form.setValue({ fecha: '2099-03-19', inicio: '13:00', fin: '15:00' });
    expect(component.selectionIssue()).toContain('reserva confirmada');
    component.solicitar();
    expect(api.solicitar).not.toHaveBeenCalled();
    component.form.patchValue({ inicio: '17:30', fin: '19:00' });
    expect(component.selectionIssue()).toContain('solicitud pendiente');
    component.form.patchValue({ inicio: '14:00', fin: '17:00' });
    expect(component.canSubmit()).toBeTrue();
  });

  it('impide horarios invertidos, iguales o pasados', () => {
    component.form.setValue({ fecha: '2099-03-19', inicio: '16:00', fin: '15:00' });
    expect(component.canSubmit()).toBeFalse();
    component.form.patchValue({ inicio: '15:00' });
    expect(component.canSubmit()).toBeFalse();
    component.form.patchValue({ fecha: '2020-01-01', inicio: '14:00', fin: '16:00' });
    expect(component.selectionIssue()).toContain('futuras');
  });

  it('no envía sin disponibilidad y recupera automáticamente un fallo de consulta', () => {
    api.disponibilidad.and.returnValue(throwError(() => new HttpErrorResponse({ status: 503 })));
    component.form.setValue({ fecha: '2099-03-19', inicio: '14:00', fin: '16:00' });
    expect(component.canSubmit()).toBeFalse();
    expect(component.availabilityError()).toBeTruthy();
    api.disponibilidad.and.returnValue(of(availability));
    refresh.next();
    expect(component.availabilityError()).toBe('');
    expect(component.canSubmit()).toBeTrue();
  });

  it('descarta consultas anteriores al cambiar de fecha', () => {
    const old = new Subject<DisponibilidadCasal>();
    api.disponibilidad.and.returnValue(old);
    component.form.controls.fecha.setValue('2099-03-19');
    api.disponibilidad.and.returnValue(of({ ...availability, fecha: '2099-04-20', ocupadas: [] }));
    component.form.controls.fecha.setValue('2099-04-20');
    old.next(availability);
    expect(component.availability()?.fecha).toBe('2099-04-20');
  });

  it('conserva disponibilidad y envío durante una actualización de fondo, sin desplazar controles', () => {
    component.form.setValue({ fecha: '2099-03-19', inicio: '14:00', fin: '16:00' });
    const updated = new Subject<DisponibilidadCasal>();
    api.disponibilidad.and.returnValue(updated);
    refresh.next();
    fixture.detectChanges();
    expect(component.availabilityLoading()).toBeTrue();
    expect(component.canSubmit()).toBeTrue();
    expect(fixture.nativeElement.querySelector('.availability').textContent).toContain('12:00');
    expect(fixture.nativeElement.querySelector('button[type=submit]').disabled).toBeFalse();
    updated.next({ ...availability, ocupadas: [{ inicio: '14:00', fin: '16:00' }] });
    expect(component.canSubmit()).toBeFalse();
  });

  it('las franjas libres se pueden elegir y el formulario envía mediante su botón', () => {
    component.form.controls.fecha.setValue('2099-03-19');
    fixture.detectChanges();
    const slot = fixture.nativeElement.querySelector('button[aria-label="Usar franja disponible de 14:00 a 17:00"]') as HTMLButtonElement;
    slot.click();
    fixture.detectChanges();
    (fixture.nativeElement.querySelector('button[type=submit]') as HTMLButtonElement).click();
    expect(api.solicitar).toHaveBeenCalledOnceWith({ fecha: '2099-03-19', inicio: '14:00', fin: '17:00' });
  });

  it('distingue solicitudes pendientes de confirmadas y no ofrece aprobación al socio', () => {
    const text = fixture.nativeElement.textContent as string;
    expect(text).toContain('Pendiente de aprobación');
    expect(text).toContain('No es una reserva confirmada');
    expect(text).not.toContain('Gestionar');
    expect(component.canApprove(own)).toBeFalse();
  });

  it('explica cuándo no queda ninguna franja disponible', () => {
    api.disponibilidad.and.returnValue(of({ ...availability, ocupadas: [{ inicio: '00:00', fin: '23:59' }], pendientesPropias: [] }));
    component.form.setValue({ fecha: '2099-03-19', inicio: '14:00', fin: '16:00' });
    fixture.detectChanges();
    expect(component.freeSlots()).toEqual([]);
    expect(component.canSubmit()).toBeFalse();
    expect(fixture.nativeElement.textContent).toContain('No quedan franjas disponibles');
  });

  it('conserva confirmación explícita para retirar una solicitud propia', () => {
    component.confirmar(own, 'cancelar');
    expect(api.resolver).not.toHaveBeenCalled();
    component.resolver();
    expect(api.resolver).toHaveBeenCalledOnceWith(1, 'cancelar');
    expect(component.confirming()).toBeNull();
  });

  for (const accion of ['aprobar', 'rechazar'] as const) {
    it(`permite ${accion} en la gestión y fuerza nueva consulta ante conflicto concurrente`, () => {
      component.admin.set(true);
      expect(component.canApprove(own)).toBeTrue();
      api.resolver.and.returnValue(throwError(() => new HttpErrorResponse({ status: 409, error: { message: 'Horario ocupado' } })));
      component.confirmar(own, accion);
      component.resolver();
      expect(component.errorMessage()).toBe('Horario ocupado');
      expect(api.actualizar).toHaveBeenCalled();
      expect(component.updating()).toBeFalse();
    });
  }
});
