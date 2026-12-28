import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { environment } from '../../../../environments/environment';
import { CasalApi } from './casal.api';

describe('CasalApi', () => {
  let api: CasalApi;
  let http: HttpTestingController;
  const url = environment.apiUrl + '/reservas_casal';

  beforeEach(() => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    api = TestBed.inject(CasalApi);
    http = TestBed.inject(HttpTestingController);
  });
  afterEach(() => http.verify());

  it('consulta cualquier fecha sin heredar el día de la agenda ni enviar un usuario', () => {
    api.disponibilidad('2099-03-19').subscribe();
    const request = http.expectOne(r => r.url === url + '/disponibilidad');
    expect(request.request.params.keys()).toEqual(['fecha']);
    expect(request.request.params.get('fecha')).toBe('2099-03-19');
    request.flush({ fecha: '2099-03-19', ahora: '2026-12-23T12:00:00+01:00', ocupadas: [], pendientesPropias: [] });
  });

  it('pide solo confirmadas en la ventana del calendario y un historial independiente', () => {
    api.listar('calendario', '2099-03-01', '2099-04-11').subscribe();
    const calendar = http.expectOne(r => r.params.get('vista') === 'calendario');
    expect(calendar.request.params.get('desde')).toBe('2099-03-01');
    expect(calendar.request.params.get('hasta')).toBe('2099-04-11');
    calendar.flush({ admin: false, items: [] });
    api.listar('solicitudes').subscribe();
    const history = http.expectOne(r => r.params.get('vista') === 'solicitudes');
    expect(history.request.params.has('desde')).toBeFalse();
    history.flush({ admin: false, items: [] });
  });

  for (const accion of ['aprobar', 'rechazar', 'cancelar'] as const) {
    it(`propaga errores al ${accion} y no los convierte en éxito`, () => {
      let failed = false;
      api.resolver(4, accion).subscribe({ error: () => { failed = true; } });
      http.expectOne(url + '/4/' + accion).flush({ message: 'Conflicto' }, { status: 409, statusText: 'Conflict' });
      expect(failed).toBeTrue();
    });
  }
});
