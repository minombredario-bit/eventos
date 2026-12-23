// Equivalente a security.role_hierarchy. Los roles asignados se conservan al editar usuarios.
const hierarchy: Record<string, string[]> = {
  ROLE_SUPERADMIN: ['ROLE_ADMIN'],
  ROLE_ADMIN: ['ROLE_ADMIN_ENTIDAD'],
  ROLE_ADMIN_ENTIDAD: ['ROLE_EVENTO', 'ROLE_CONTABLE'],
  ROLE_EVENTO: ['ROLE_USER'],
  ROLE_CONTABLE: ['ROLE_USER'],
};

export function effectiveRoles(assigned: readonly string[]): string[] {
  const roles = new Set(assigned);
  for (const role of roles) {
    for (const inherited of hierarchy[role] ?? []) roles.add(inherited);
  }
  return [...roles];
}
