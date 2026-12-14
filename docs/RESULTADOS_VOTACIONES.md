# Escrutinios diarios y papeletas de Votaciones

En **Votaciones → Resultados diarios**, la pantalla **Resultados y consolidación** permite al administrador registrar **un total general de todos los locales por jornada y fecha**, guardar varios días, consolidarlos y publicar un único resultado general. No se registra un voto individual, no se pregunta qué eligió una persona y no se modifica el padrón de consulta ni el seguimiento territorial.

## Segunda vuelta CCAF 2026

En **Votaciones → Resultados diarios**, selecciona la jornada con slug `ccaf_segunda_vuelta_2026`, elige la fecha y pulsa **Abrir día**. Para cada fecha nueva se presenta únicamente **Segunda vuelta CCAF**, aunque el proceso asociado tenga otro código. Completa Los Héroes, 18 de Septiembre, Nulos y Blancos. Usa 0 si una cantidad es cero. Guarda el día y, tras registrar todas las fechas, consolida y revisa antes de publicar.

Por ejemplo, con 12 votos por Los Héroes, 8 por 18 de Septiembre, 2 nulos y 1 blanco, hay 20 votos válidos y 23 papeletas emitidas. Las barras muestran 60 % y 40 %. La participación considera las 23 papeletas.

La clave de la segunda vuelta es independiente de la primera. Conserva la jornada original y sus fechas. El enlace público de la segunda vuelta es `/resultados-votacion?jornada=ccaf_segunda_vuelta_2026` y solo estará disponible tras publicar.

La consulta de local de la segunda vuelta muestra **Resultados de votación primera vuelta** mientras la segunda no tenga resultados públicos. El enlace apunta a la jornada anterior más reciente con resultados publicados de afiliación CCAF, aunque su padrón ya no esté abierto. Guardar días o preparar un consolidado no cambia el enlace.

Al publicar, la siguiente carga de la consulta muestra **Resultados de votación segunda vuelta** y dirige a esa jornada. Si se retira la publicación, vuelve a aparecer la primera vuelta cuando está disponible. Si ninguna vuelta tiene resultados públicos, se muestra un aviso sin enlace.

## Configurar otros procesos

1. Como administrador, abre **Votaciones → Configuración**. Busca el proceso y pulsa **Configurar papeletas**. Los procesos del catálogo tienen **Ver papeletas**.
2. Indica el título, la pregunta y entre 2 y 20 alternativas distintas, una por línea. El sistema añade **Nulos** y **Blancos**. Pulsa **Guardar papeleta**.
3. En **Jornadas**, asocia el proceso a la jornada en borrador. Cada proceso personalizado aporta una papeleta. Si hay una papeleta exclusiva por slug, la pantalla de configuración la identifica y ofrece acceso directo al escrutinio.
4. Revisa las alternativas antes de guardar el primer día. Cuando se utiliza la papeleta, queda en modo de lectura incluso si se desasocia el proceso o se desactiva. Para cambiar de alternativas después de ese momento, crea otro proceso y una jornada independiente.

## Papeletas predefinidas

| Papeleta | Opciones | Proceso de la jornada |
| --- | --- | --- |
| Desafiliación CCAF | Sí / No a desafiliarse de CCAF Los Andes | `CCAF` |
| Afiliación CCAF | Los Héroes / 18 de Septiembre / La Araucana | `CCAF` |
| Consulta Mutual | ACHS / ISL / IST / Mutual | `CONSULTA_MUTUALIDADES` |
| Segunda vuelta CCAF | Los Héroes / 18 de Septiembre | `CCAF_SEGUNDA_VUELTA_2026` o slug exclusivo `ccaf_segunda_vuelta_2026` |

Cada papeleta registra además **nulos y blancos**. Votos válidos = suma de sus opciones. Total de papeletas = válidos + nulos + blancos. Los porcentajes se calculan sobre los válidos de cada papeleta; con cero válidos se muestra 0 %. No se suman las tres papeletas para calcular personas ni se presupone que deban tener igual total. No se aplican umbrales legales ni se proclaman ganadores.

### Participación y animaciones

En la vista pública y la revisión administrativa del consolidado se muestra el avance respecto del padrón total de la jornada: **cantidad de votantes, personas del padrón y porcentaje**. Administración también muestra la participación del día seleccionado cuando ya está guardado; los cambios sin guardar del formulario no alteran ese indicador. Por definición de este informe, votantes es el **mayor total de papeletas**, incluyendo nulos y blancos, del período mostrado. Para un día se comparan sus papeletas; para el acumulado o consolidado se suman primero los días por papeleta y se elige el mayor total acumulado. No se suman papeletas distintas ni máximos diarios.

El padrón corresponde a la **carga vigente de esa jornada**, contando cada RUT normalizado una sola vez aunque tenga varias asignaciones a establecimientos. Se consulta únicamente el agregado y no se envían RUT ni nombres a la página. Los resultados públicos siguen usando sólo los días y conteos de la versión publicada; las cargas o correcciones pendientes de resultados no alteran el numerador público. Si se actualiza el padrón, cambia el denominador vigente mostrado.

Desde el parche de padrón definitivo, **preparar una carga definitiva no modifica los resultados públicos**. Se conserva el denominador vigente hasta pulsar **Publicar padrón definitivo**. Desde esa publicación, participación diaria y acumulada usan el total de personas únicas de esa versión definitiva; preparar otra versión tampoco cambia ese total hasta publicarla. Se conservan los votos y la copia de resultados publicada.

Sólo con padrón definitivo publicado se añade a cada alternativa el **porcentaje sobre el padrón habilitado**. Las barras conservan el porcentaje sobre votos válidos; nulos y blancos forman parte de la participación, pero no del respaldo de una alternativa. Ambos indicadores se identifican por separado y no proclaman ganadores ni certifican automáticamente un quórum. Antes de la primera publicación definitiva, las jornadas conservan el mensaje referencial y su presentación anterior.

La revisión privada del padrón definitivo compara el denominador vigente y el propuesto con los escrutinios **ya publicados**, tanto acumulados como por fecha; no incorpora correcciones pendientes de resultados. Su operación y certificado opcional se describen en `docs/CONSULTA_LOCAL_VOTACION.md`.

Con padrón ausente o vacío se conservan los votantes y se muestra «—» en el porcentaje. Si los votantes superan al padrón, se informa la inconsistencia, se conserva el porcentaje real y se limita el relleno al 100 %. No se modifica ni rechaza un escrutinio histórico por este indicador.

Las barras, votos, totales y porcentajes se animan una sola vez al entrar en pantalla, con el patrón documentado en `docs/DESIGN_SYSTEM.md`. La duración es un segundo y no se altera la base de cálculo de las opciones: sus porcentajes siguen usando votos válidos. Sin JavaScript, con movimiento reducido o al imprimir, los resultados finales permanecen legibles. Se reutilizan los tonos azules institucionales y los paneles claros existentes.

El catálogo predefinido está en `config/votaciones.php`, secciones `papeletas` y `papeleta_por_jornada`. Las claves históricas se conservan sin reutilizarlas. La columna `procesos_votacion.papeleta` guarda la definición personalizada y su clave de revisión. No es necesario volver a importar el Excel.

Los días ya guardados conservan sus papeletas aunque posteriormente se cambien los procesos de la jornada. Las nuevas fechas utilizan los procesos vigentes; los acumulados leen las papeletas efectivamente registradas, sin descartar las anteriores.

## Ingreso y correcciones

1. En **Registrar días**, seleccionar la jornada y la fecha y pulsar **Abrir día**. Se admite una fecha real hasta el día actual de `America/Santiago`, sin fechas futuras. La fecha de referencia de la jornada no limita las múltiples fechas de votación.
2. Completar **todas** las cantidades como enteros de 0 a 1.000.000, incluyendo ceros expresos. El navegador calcula los totales al instante; el servidor valida los valores.
3. Pulsar **Guardar escrutinio del día**. Seleccionar otra fecha arriba y repetir. Por ejemplo, guardar el 23, 26, 27, 28 y 29 de octubre después del cierre de cada fecha. Los días anteriores se conservan; guardarlos no publica resultados.
4. Revisar **Días registrados que se van a consolidar**. La tabla presenta cada fecha, los totales de cada papeleta y la suma general. Se incluyen **todos los días guardados de esa jornada**, aunque sigan en borrador. La aplicación no supone que ya se hayan ingresado todas las fechas previstas: el administrador debe comprobar la lista.
5. Pulsar **Consolidar todos los días**. Se prepara una versión que conserva fechas, opciones y sumas. Revisar las papeletas consolidadas y pulsar **Publicar consolidado**. No hay que publicar cada día por separado.
6. Para corregir, pulsar **Editar día**, modificar y guardar. **El público conserva la última versión publicada**, sin incluir las correcciones ni nuevas fechas pendientes. Volver a consolidar y publicar para actualizar los resultados. Si alguien modifica los días entre la revisión y la publicación, se rechaza la versión desactualizada y se pide reconsolidar.

La combinación jornada/fecha es única. Las operaciones bloquean la jornada en una transacción y usan una versión del registro diario y una huella de los datos consolidados. Si otro administrador cambió el día, el formulario anterior se rechaza con un aviso de recarga; nunca se acumula el mismo envío ni se sobrescribe silenciosamente. Repetir la consolidación de los mismos datos reutiliza la versión ya preparada; repetir una publicación activa no duplica la bitácora. No hay acción de eliminación. Guardados, correcciones, consolidaciones, publicaciones y retiros quedan en la bitácora existente. Un fallo de bitácora revierte la operación completa.

## Publicación

La vista **`/resultados-votacion?jornada=<slug>`** no requiere login. Presenta la última versión del **consolidado publicado**, con todas las fechas que incluía al prepararlo. Permite consultar el total general o el detalle de una fecha incluida, mediante los botones o `&fecha=AAAA-MM-DD`. El detalle diario se calcula sobre la misma copia publicada; no mezcla borradores posteriores.

Guardar días y preparar un consolidado no publica. **Publicar consolidado** sustituye la versión pública anterior de forma atómica y conserva su copia para historial. **Retirar consolidado publicado** oculta los resultados hasta una nueva publicación; no hace reaparecer las publicaciones diarias antiguas. La publicación de resultados es independiente de la consulta por RUT y del seguimiento territorial. Una jornada suspendida no muestra resultados públicos. El enlace de una jornada sin publicación devuelve 404; la portada sin parámetros informa que aún no hay resultados. No se exponen observaciones, usuarios, datos del padrón ni revisiones pendientes, y las respuestas no se almacenan en caché HTTP. La consulta del local incluye un enlace a los resultados en el pie de página.

Las publicaciones diarias realizadas con el parche anterior se conservan y se siguen mostrando hasta publicar el primer consolidado. Las rutas diarias antiguas permanecen por compatibilidad, pero una jornada que ya preparó una consolidación no admite nuevas publicaciones diarias por esa vía. Al publicar el primer consolidado se usan todos los días registrados, independientemente de sus marcas diarias históricas.

Las copias y sus versiones se guardan en `votacion_resultados_consolidados`. Las fechas y el resumen se serializan como JSON en columnas TEXT para conservar el orden de las papeletas y opciones en MySQL. El modelo impide modificar el contenido de una versión o eliminarla; los cambios de votos requieren una versión nueva. Las etiquetas del consolidado publicado no cambian si después se modifica el catálogo de papeletas.

Las rutas de ingreso y publicación exigen autenticación, correo verificado, rol **admin**, acceso al módulo y CSRF. Tener permisos operativos de votaciones con otro rol no habilita estas acciones. Se reutilizan roles existentes sin añadir permisos ni eventos de notificación.

## Logos en la consulta por RUT

Se muestra el logo del local de votación y del lugar de trabajo. Ambos se obtienen de `admision_establecimientos.logo_path` mediante `Establecimiento.admisionPerfil.logoUrl()`, como en Centro de Operaciones. El destino se busca por `RBD_LUGAR_DE_VOTACION` y el origen por el `RBD` del padrón, nunca por el ID interno del establecimiento. Si falta el catálogo o el logo, aparece un icono de establecimiento. Completar el perfil de Admisión existente actualiza la siguiente consulta. No se copian imágenes al padrón ni se crean columnas para logos.

## Despliegue de las papeletas en cPanel

Con las tablas de procesos, resultados diarios y consolidados ya instaladas, respaldar la base y revisar las migraciones pendientes. El parche añade una columna opcional de texto a `procesos_votacion` para las papeletas personalizadas. No cambia registros, índices ni claves foráneas. Reutiliza los recursos compilados del módulo.

```bash
cd /home/slepac/apps/slep_postulaciones
/opt/cpanel/ea-php83/root/usr/bin/php artisan migrate:status
/opt/cpanel/ea-php83/root/usr/bin/php artisan migrate --path=database/migrations/2026_12_13_120000_add_papeleta_to_procesos_votacion.php --force
/opt/cpanel/ea-php83/root/usr/bin/php artisan optimize:clear
/opt/cpanel/ea-php83/root/usr/bin/php artisan route:list --path=gestion/votaciones/admin/procesos
```

## Instalación previa de resultados diarios y consolidados

Requiere las tablas existentes del módulo de Votaciones y `votacion_resultados_diarios` del parche anterior. Esta ampliación agrega `votacion_resultados_consolidados`, sin modificar ni borrar los resultados diarios existentes y sin variables `.env` nuevas. Desplegar código, respaldar la base de datos y revisar primero las pendientes:

```bash
cd /home/slepac/apps/slep_postulaciones
/opt/cpanel/ea-php83/root/usr/bin/php artisan migrate:status
# Si las migraciones anteriores de Votaciones ya están aplicadas:
# Sólo si la tabla diaria aún no está instalada:
/opt/cpanel/ea-php83/root/usr/bin/php artisan migrate --path=database/migrations/2026_10_22_010000_create_votacion_resultados_diarios.php --force
/opt/cpanel/ea-php83/root/usr/bin/php artisan migrate --path=database/migrations/2026_10_22_020000_create_votacion_resultados_consolidados.php --force
/opt/cpanel/ea-php83/root/usr/bin/php artisan optimize:clear
/opt/cpanel/ea-php83/root/usr/bin/php artisan route:list --path=resultados
```

La ampliación de participación y animaciones no requiere migraciones adicionales a las ya indicadas, dependencias nuevas ni colas. Compilar con `npm run build` y desplegar también el manifiesto y los recursos de `public/build`, incluidos `progreso-animado` y el CSS de resultados. Para logos, mantener el disco de medios de Admisión y su acceso público ya utilizados por el sistema. Un rollback eliminaría los escrutinios: no forma parte de la actualización habitual.

Antes de cargar datos reales, comprobar en un entorno de pruebas: guardar al menos tres fechas sin publicación pública, consolidar las tres, revisar sumas y publicar en una acción; añadir/corregir un día y comprobar que la versión pública permanece igual; volver a consolidar y publicar; consultar una fecha y retirar el consolidado. Las pruebas automatizadas usan exclusivamente SQLite en memoria, datos ficticios y almacenamiento temporal; no envían mensajes.
