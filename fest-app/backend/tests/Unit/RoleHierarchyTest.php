<?php

namespace App\Tests\Unit;

use App\Entity\Entidad;
use App\Entity\Evento;
use App\Entity\Usuario;
use App\Security\Voter\EventoVoter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Yaml\Yaml;

final class RoleHierarchyTest extends TestCase
{
    public function testPermissionsAndScope(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/security.yaml');
        $roles = new RoleHierarchy($config['security']['role_hierarchy']);
        $local = $roles->getReachableRoleNames(['ROLE_ADMIN_ENTIDAD']);
        self::assertEqualsCanonicalizing(['ROLE_ADMIN_ENTIDAD', 'ROLE_EVENTO', 'ROLE_CONTABLE', 'ROLE_USER'], $local);
        self::assertContains('ROLE_ADMIN_ENTIDAD', $roles->getReachableRoleNames(['ROLE_SUPERADMIN']));
        self::assertNotContains('ROLE_ADMIN_ENTIDAD', $roles->getReachableRoleNames(['ROLE_EVENTO', 'ROLE_CONTABLE']));

        $a = $this->createStub(Entidad::class);
        $a->method('getId')->willReturn('a');
        $b = $this->createStub(Entidad::class);
        $b->method('getId')->willReturn('b');
        $voter = new EventoVoter($roles);
        foreach (['ROLE_ADMIN_ENTIDAD', 'ROLE_ADMIN', 'ROLE_SUPERADMIN'] as $role) {
            $user = (new Usuario())->setEntidad($a)->setRoles([$role]);
            $token = new UsernamePasswordToken($user, 'api', [$role]);
            foreach ([EventoVoter::VIEW, EventoVoter::EDIT] as $permission) {
                self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, (new Evento())->setEntidad($a), [$permission]));
                self::assertSame($role === 'ROLE_SUPERADMIN' ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
                    $voter->vote($token, (new Evento())->setEntidad($b), [$permission]));
            }
        }
    }
}
