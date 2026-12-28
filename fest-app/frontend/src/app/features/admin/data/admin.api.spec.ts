import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { AdminApi } from './admin.api';

describe('AdminApi exportarUsuariosExcel', () => {
  for (const filtro of ['censado', 'no_censado', 'todos'] as const) {
    it('mantiene los filtros sin paginar para ' + filtro, () => {
      TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
      const api = TestBed.inject(AdminApi);
      const http = TestBed.inject(HttpTestingController);
      const soloCumples = filtro === 'censado';
      api.exportarUsuariosExcel({
        filtro, soloCumples, search: soloCumples ? ' ana@example.org ' : ' Ana ',
        tipoPersona: 'adulto', mesNacimientoDesde: '2', mesNacimientoHasta: '5',
      }).subscribe();

      const req = http.expectOne(r => r.url.endsWith('/admin/usuarios-exportar-excel'));
      const params = req.request.params;
      expect(params.get('pagination')).toBe('false');
      expect(params.has('page')).toBeFalse();
      expect(params.has('itemsPerPage')).toBeFalse();
      expect(params.get('soloCumples')).toBe(soloCumples ? '1' : null);
      expect(params.get('exists[fechaAltaCenso]')).toBe(filtro === 'censado' ? 'true' : null);
      expect(params.get('exists[fechaBajaCenso]')).toBe(filtro === 'todos' ? null : String(filtro === 'no_censado'));
      expect(params.get('tipoPersona')).toBe('adulto');
      expect(params.get('mesNacimientoDesde')).toBe('2');
      expect(params.get('mesNacimientoHasta')).toBe('5');
      expect(params.get('email')).toBe(soloCumples ? 'ana@example.org' : null);
      expect(params.get('nombreCompleto')).toBe(soloCumples ? null : 'Ana');
      req.flush(new Blob());
      http.verify();
    });

    describe('AdminApi cargos de entidad', () => {
      it('solicita solo las relaciones activas del tipo seleccionado sin paginación', () => {
        TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
        const api = TestBed.inject(AdminApi);
        const http = TestBed.inject(HttpTestingController);
        let cargos: unknown;

        api.getTipoEntidadCargos('tipo-falla').subscribe((items) => cargos = items);

        const req = http.expectOne(r => r.url.endsWith('/tipo_entidad_cargos'));
        expect(req.request.params.get('tipoEntidad')).toBe('/api/tipo_entidads/tipo-falla');
        expect(req.request.params.get('activo')).toBe('true');
        expect(req.request.params.get('pagination')).toBe('false');
        const relations = [{ id: '1', cargoMaster: { id: 'cargo', nombre: 'Presidente' } }];
        req.flush({ member: relations });
        expect(cargos).toEqual(relations);
        http.verify();
      });
    });
  }
});
