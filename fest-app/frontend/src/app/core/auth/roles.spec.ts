import { effectiveRoles } from './roles';

describe('Permisos heredados', () => {
  it('incluye eventos y contabilidad en la administración de entidad', () => {
    expect(effectiveRoles(['ROLE_ADMIN_ENTIDAD']).sort()).toEqual(
      ['ROLE_ADMIN_ENTIDAD', 'ROLE_CONTABLE', 'ROLE_EVENTO', 'ROLE_USER']
    );
  });

  it('incluye toda la jerarquía para superadmin', () => {
    expect(effectiveRoles(['ROLE_SUPERADMIN']).sort()).toEqual(
      ['ROLE_ADMIN', 'ROLE_ADMIN_ENTIDAD', 'ROLE_CONTABLE', 'ROLE_EVENTO', 'ROLE_SUPERADMIN', 'ROLE_USER']
    );
  });

  it('no eleva los perfiles especializados', () => {
    expect(effectiveRoles(['ROLE_CONTABLE', 'ROLE_EVENTO'])).not.toContain('ROLE_ADMIN_ENTIDAD');
  });
});
