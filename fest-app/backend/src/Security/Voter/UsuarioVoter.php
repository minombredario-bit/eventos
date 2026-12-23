<?php

namespace App\Security\Voter;

use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

use App\Entity\Usuario;
use App\Enum\TipoPersonaEnum;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Voter para controlar acceso a Usuarios.
 *
 * Atributos:
 * - VIEW: Ver perfil de usuario
 * - EDIT: Editar perfil de usuario
 * - DELETE: Eliminar usuario (solo superadmin)
 */
class UsuarioVoter extends Voter
{
    public function __construct(private readonly RoleHierarchyInterface $hierarchy) {}

    public const VIEW = 'USUARIO_VIEW';
    public const EDIT = 'USUARIO_EDIT';
    public const DELETE = 'USUARIO_DELETE';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [
            self::VIEW,
            self::EDIT,
            self::DELETE,
        ], true)
            && $subject instanceof Usuario;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();

        if (!$user instanceof Usuario) {
            return false;
        }

        /** @var Usuario $targetUser */
        $targetUser = $subject;

        return match ($attribute) {
            self::VIEW => $this->canView($targetUser, $user),
            self::EDIT => $this->canEdit($targetUser, $user),
            self::DELETE => $this->canDelete($targetUser, $user),
            default => false,
        };
    }

    /**
     * Puede ver el usuario si:
     * - Es superadmin
     * - Es admin de la misma entidad
     * - Es el propio usuario
     * - Existe una relación de amistad/familia entre ellos
     */
    private function canView(Usuario $targetUser, Usuario $user): bool
    {
        if ($this->isSuperadmin($user)) {
            return true;
        }

        if ($this->isAdminOfSameEntidad($user, $targetUser)) {
            return true;
        }

        if ($user->getId() === $targetUser->getId()) {
            return true;
        }

        // Puede ver a usuarios con los que tiene una relación (grupo familiar/amistad)
        return $this->tienenRelacion($user, $targetUser);
    }

    private function tienenRelacion(Usuario $user, Usuario $targetUser): bool
    {
        foreach ($user->getRelacionesOrigen() as $relacion) {
            if ($relacion->getUsuarioDestino()->getId() === $targetUser->getId()) {
                return true;
            }
        }

        foreach ($user->getRelacionesDestino() as $relacion) {
            if ($relacion->getUsuarioOrigen()->getId() === $targetUser->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Puede editar el usuario si:
     * - Es superadmin
     * - Es admin de la misma entidad
     * - Es el propio usuario
     * - Existe relación y el usuario destino es infantil (permite editar datos de hijos)
     */
    private function canEdit(Usuario $targetUser, Usuario $user): bool
    {
        if ($this->isSuperadmin($user)) {
            return true;
        }
        if ($this->isSuperadmin($targetUser)) {
            return false;
        }

        if ($this->isAdminOfSameEntidad($user, $targetUser)) {
            return true;
        }

        if ($user->getId() === $targetUser->getId()) {
            return true;
        }

        // Permite editar a un usuario infantil si existe relación (padre/tutor editando a hijo)
        if ($targetUser->getTipoPersona() === TipoPersonaEnum::INFANTIL && $this->tienenRelacion($user, $targetUser)) {
            return true;
        }

        return false;
    }

    /**
     * Puede eliminar solo el superadmin.
     */
    private function canDelete(Usuario $targetUser, Usuario $user): bool
    {
        return $this->isSuperadmin($user);
    }

    private function isSuperadmin(Usuario $user): bool
    {
        return in_array('ROLE_SUPERADMIN', $this->hierarchy->getReachableRoleNames($user->getRoles()), true);
    }

    private function isAdminOfSameEntidad(Usuario $user, Usuario $targetUser): bool
    {
        if (!in_array('ROLE_ADMIN_ENTIDAD', $this->hierarchy->getReachableRoleNames($user->getRoles()), true)) {
            return false;
        }

        return $user->getEntidad()?->getId() === $targetUser->getEntidad()?->getId();
    }
}
