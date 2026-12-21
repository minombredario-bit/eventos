# Modernización de FestApp

## Alcance y orden de trabajo

La aplicación que construye Compose está en `fest-app`. Los manifiestos Composer de la raíz del repositorio apuntan a otro árbol sin `src/` en esa raíz. No usarlos para instalar el backend. Las rutas siguientes parten de `fest-app`.

1. Registrar las versiones de los locks y los errores de partida antes de tocar las dependencias. Conservar los cambios locales de pagos, los volúmenes y los ficheros privados.
2. Separar la configuración privada del contexto de construcción. Validar Compose sin arrancar contenedores de aplicación.
3. Pasar de Symfony 7.3 a 7.4 LTS, comprobar requisitos y deprecaciones antes de abordar Symfony 8. Para Angular comprobar cada salto 19 → 20 → 21 → 22 con su CLI, TypeScript y adaptador de Quill.
4. Comparar permisos, contratos HTTP y pantallas con la versión anterior sobre datos sintéticos. Bloquear la promoción si hay regresiones o faltan pruebas esenciales.

## Versiones y decisiones

| Componente | Base | Resultado |
|---|---|---|
| PHP en Docker | 8.2 | 8.5, verificada 8.5.14 en la etapa php_base |
| Composer | 2.5.1 del host y latest en DEV | 2.11.4 portátil para resolver, rama 2 en Docker |
| Symfony FrameworkBundle | 7.3.11 | 7.4.27 LTS |
| API Platform | 4.2.6 | 4.4.12 |
| Doctrine ORM y DoctrineBundle | 3.6.2 y 2.18.2 | 3.8.0 y 2.19.4 |
| PhpSpreadsheet y Dompdf | 2.4.3 y 3.1.5 | 2.4.10 y 3.1.6 |
| Web Push y Lexik JWT | 10.0.3 y 3.2.0 | 10.1.0 y 3.2.0 |
| PHPUnit | 11.5.55 | 11.5.58 |
| Node en Docker y npm de trabajo | 22 y 11.5.1 | 24 LTS y 12.2.3 |
| Angular y CLI | 19.2.22 y 19.2.26 | 22.3.4 y 22.3.2 |
| TypeScript, RxJS y Zone.js | 5.5.4, 7.8.2 y 0.15.1 | 6.0.3, 7.8.2 y 0.16.4 |
| Chart.js, ngx-quill y Quill | 4.5.1, 27.1.2 y 2.0.3 | 4.6.3, 31.0.1 y 2.0.3 |
| Nginx | 1.27-alpine | stable-alpine |

El host conserva PHP 8.2.36 y Composer 2.5.1. Para trabajar con el nuevo lock se necesita el intérprete nuevo. PHP 8.6 y Symfony 8.2 son ramas estables posteriores. Se eligieron PHP 8.5 y Symfony 7.4 por la cobertura comprobable de extensiones, el soporte LTS y los errores de partida. Para avanzar, validar las deprecaciones de la aplicación y las restricciones de los bundles en una matriz independiente. También quedan pendientes saltos mayores de PHPUnit, DoctrineBundle y PhpSpreadsheet. Las etiquetas flotantes de las imágenes requieren volver a comprobar la versión y fijar los digest antes de promover.

El lock de la raíz estaba incompleto respecto a su manifiesto. Se resolvió con sus propios requisitos conservando las extensiones declaradas. Los avisos de Composer bajaron de 48 en seis paquetes a cero en la raíz y de 228 en 32 paquetes a cero en el backend. Se retiró la excepción global que permitía resolver paquetes inseguros en ambos proyectos. Los recuentos corresponden al momento del análisis.

## Estado final

Consulta [la validación y el procedimiento de secretos](VALIDACION.md) para el arranque, las pruebas ejecutadas y los riesgos pendientes.

## Validación antes de promover

No arrancar el servicio PHP de producción para probar la imagen. Su entrada ejecuta migraciones, importa archivos antiguos y comprueba el superadministrador. Revisar previamente las migraciones de pagos, duplicidades de esquema y la recuperación desde copia de seguridad. La actualización del volumen de MySQL 8.0 a 8.4 LTS debe ensayarse por separado sobre una copia.

- Instalar desde los locks en un espacio limpio. Comprobar `composer validate`, `composer audit --locked`, `composer check-platform-reqs`, PHPUnit, lint del contenedor Symfony, `npm ci`, `npm audit`, compilación de producción y pruebas del navegador.
- En PRE aislado, probar inicio y renovación de sesión, rechazo de JWT inválido, acceso cruzado entre entidades, permisos de administración y contabilidad, alta y baja de inscripciones, importaciones, exportaciones y correo. Simular pagos, reintentos, notificaciones duplicadas y devoluciones sin contactar con la pasarela real.
- Comparar rutas, códigos HTTP y respuestas JSON. Comprobar navegación por teclado, foco en modales, filtros, tablas, paginación, menús, caché del service worker y actualización de la PWA en móvil y escritorio.

Referencias oficiales de [PHP](https://www.php.net/supported-versions.php), [Symfony](https://symfony.com/releases), [Angular](https://angular.dev/reference/versions) y [secretos de Compose](https://docs.docker.com/compose/how-tos/use-secrets/).
