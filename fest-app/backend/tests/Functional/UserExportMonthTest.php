<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Entidad;
use App\Entity\Usuario;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class UserExportMonthTest extends KernelTestCase
{
    public function testBirthMonthMatchesAcrossYears(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->beginTransaction();
        try {
            $id = bin2hex(random_bytes(5));
            $entity = (new Entidad())->setNombre('Test')->setSlug('export-'.$id)
                ->setTemporadaActual(date('Y'))->setCodigoRegistro($id)->setEmailContacto($id.'@example.invalid');
            $em->persist($entity);
            foreach (['1990-02-01', '2000-02-29', '1993-03-01'] as $index => $date) {
                $em->persist((new Usuario())->setNombre('Test')->setApellidos('Export')->setEntidad($entity)
                    ->setEmail($index.$id.'@example.invalid')->setPassword(bin2hex(random_bytes(32)))
                    ->setFechaNacimiento(new \DateTimeImmutable($date)));
            }
            $em->flush();
            $count = $em->getRepository(Usuario::class)->createQueryBuilder('u')
                ->select('COUNT(u.id)')->where('u.entidad = :entity')
                ->andWhere('MONTH(u.fechaNacimiento) = :month')
                ->setParameter('entity', $entity)->setParameter('month', 2)
                ->getQuery()->getSingleScalarResult();
            self::assertSame(2, (int) $count);
        } finally {
            $em->rollback();
        }
    }
}
