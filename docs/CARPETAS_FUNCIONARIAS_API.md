# Carpetas funcionarias · Contrato del piloto

El piloto consulta el padrón de **agosto de 2026**. Las dos rutas reciben JSON por POST. En producción requieren HTTPS y un token Bearer de una integración técnica activa con fecha de vencimiento.

| Ruta | Capacidad exacta | Respuesta |
| --- | --- | --- |
| `POST /api/v1/padron/vinculos/consultar` | `padron:vinculos:consultar` | `200` con los vínculos y el estado por RUN |
| `POST /api/v1/carpetas-funcionarias` | `carpetas-funcionarias:crear` | `201` al crear, `200` al abrir una carpeta existente, `422` si requiere revisión |

En **Administración → Integraciones API de funcionarios**, crea una integración para cada capacidad que necesite el consumidor. El token se muestra una vez. La renovación revoca el anterior. Las integraciones existentes que consultan `POST /api/v1/funcionarios/consultar` mantienen su autorización y su contrato.

Cada integración tiene su límite configurado de 1 a 300 peticiones por minuto para el piloto. Las dos rutas comparten ese límite por integración. Hay además un límite de ingreso de 60 peticiones por minuto por IP, configurable en `funcionario_consulta.unauthenticated_requests_per_minute`.

| HTTP | Significado |
| --- | --- |
| `401` | Falta el token, es inválido o venció |
| `403` | La integración está suspendida, el token carece de capacidad explícita o expiración, o la conexión en producción no usa HTTPS |
| `422` | Petición inválida o creación que requiere revisión |
| `429` | Límite excedido. Reintentar según `Retry-After` |
| `503` | Operación temporalmente indisponible. Se puede reintentar la creación con los mismos datos |

Las respuestas llevan `Cache-Control: no-store, private` y `X-Request-ID`. La actividad autenticada registra la referencia, integración, operación, fecha y resultado en la auditoría de integraciones. Los dos endpoints del piloto omiten el RUN y su huella en la auditoría.

## Consultar vínculos

```json
{
  "anio": 2026,
  "mes": 8,
  "ruts": ["99.000.001-8", "990000026"]
}
```

`ruts` admite entre 1 y 100 cadenas de texto. El RUN debe incluir un dígito verificador válido. Se acepta con o sin puntos y guion. Se devuelve en forma compacta, en el orden de su primera aparición y una vez por RUN normalizado. Una solicitud inválida devuelve `422` con `error: solicitud_invalida`. Para un RUN inválido, `indices_invalidos` indica sus posiciones en la lista desde cero.

```json
{
  "anio": 2026,
  "mes": 8,
  "resultados": [
    {
      "rut": "990000018",
      "estado": "encontrado",
      "vinculos": [
        {"establecimiento_id": 1, "rbd": 99991, "rbd_padron": [99991], "observaciones": []},
        {"establecimiento_id": 2, "rbd": 99992, "rbd_padron": [99992], "observaciones": []}
      ]
    },
    {
      "rut": "990000026",
      "estado": "sin_coincidencia",
      "vinculos": []
    }
  ]
}
```

Se agrupan los contratos del período por `establecimiento_id`. `rbd` contiene el RBD válido del catálogo o `null`. `rbd_padron` contiene los valores positivos distintos observados en ese grupo. Las filas sin establecimiento asociado se agrupan por RBD del padrón para facilitar su revisión.

| Observación | Condición |
| --- | --- |
| `establecimiento_no_identificado` | Falta la asociación al catálogo de establecimientos |
| `rbd_ausente` | Falta un RBD positivo en el padrón o en el establecimiento asociado |
| `rbd_inconsistente` | Un RBD del padrón difiere del RBD registrado en el catálogo |

Envía `"incluir_fuentes": true` para el cruce de expedientes. Cada resultado agrega `fuentes.funcionarios_ac_autorizados`, `fuentes.autorizacion_ac_vigente`, `fuentes.reemplazos_personal`, `motivo` y `carpeta_id`. Ambos cruces usan la columna normalizada e indexada `rut_consulta_api`. Si omites la opción o envías `false`, se mantiene la respuesta del padrón de agosto de 2026.

Las dos banderas de Administración Central valen `true` cuando existe al menos una autorización con estado `activo`. Su fecha de inicio debe ser nula o igual o anterior a hoy y su fecha de término debe ser nula o igual o posterior a hoy. La consulta SQL usa la fecha de Chile continental (`America/Santiago`) e ignora las autorizaciones inactivas, futuras y vencidas.

| Coincidencia al incluir fuentes | Resultado |
| --- | --- |
| Una autorización central vigente y ningún vínculo en agosto | `encontrado` con `vinculos: []` |
| Autorización central vigente y vínculos en agosto | `revision_requerida` con `motivo: dependencia_ac_en_revision` y todos los vínculos del padrón |
| Más de una autorización central vigente | `revision_requerida` con `motivo: dependencia_ac_en_revision` |
| Vínculos solo en el padrón de agosto | Conserva el resultado del padrón |
| Ninguna coincidencia aplicable | `sin_coincidencia` con `vinculos: []` |

Si algún vínculo tiene observaciones, el estado del RUN es `revision_requerida` y la respuesta de la consulta sigue siendo `200`.

## Crear o abrir una carpeta

```json
{"rut": "990000018", "anio": 2026, "mes": 8}
```

Laravel vuelve a consultar el padrón de agosto y las autorizaciones vigentes de Administración Central. Los vínculos con establecimientos se toman del padrón. Una coincidencia exclusiva en Administración Central permite crear o abrir una carpeta con `vinculos: []`.

```json
{
  "anio": 2026,
  "mes": 8,
  "estado": "creada",
  "id": "b7ef166a-5392-453f-b3e8-3103a3b3bc0f",
  "vinculos": [
    {"establecimiento_id": 1, "rbd": 99991},
    {"establecimiento_id": 2, "rbd": 99992}
  ]
}
```

Al repetir la petición con vínculos válidos, la respuesta es `200`, `estado: reutilizada` y el mismo UUID. El reintento incorpora correcciones válidas del padrón de agosto a los vínculos de ese período. Las restricciones únicas cubren el RUN normalizado de la carpeta y la combinación carpeta, establecimiento, año y mes.

Si faltan coincidencias aplicables o existen observaciones, la respuesta es `422` sin cambios en la carpeta ni en sus vínculos. El cuerpo incluye `anio`, `mes`, `estado: revision_requerida`, `motivo` (`sin_coincidencia`, `vinculos_inconsistentes` o `dependencia_ac_en_revision`) y `vinculos` con el formato de la consulta. Una petición inválida devuelve `422` con `error: solicitud_invalida`.

## Vista y acceso

| Ruta web | Acceso |
| --- | --- |
| `GET /carpetas-funcionarias` | Listado paginado por alcance del rol activo |
| `GET /carpetas-funcionarias/{uuid}` | Carpeta dentro del alcance, visible desde su creación. Una carpeta fuera de alcance responde `404` |
| `POST /carpetas-funcionarias` | Alta o apertura central desde el formulario web con sesión y CSRF. Si el RUN no coincide con ninguna fuente, el formulario indica «No se encuentra registro para el RUN ingresado». |

El rol activo `admin` o `coordinador_gdp` accede de forma central, crea carpetas y ve la evidencia histórica. Los roles `funcionario_estab`, `funcionario_establecimiento`, `funcionario_directivo_estab` y `funcionario_directivo_establecimiento` consultan expedientes del personal vigente en el establecimiento asignado a su cuenta. El servidor comprueba la asignación y el padrón vigente del SGA en el listado y en el detalle, incluidas las fechas del contrato cuando están registradas. Agosto sirve como evidencia histórica de alta.

Para la etapa de documentos, el modelo define el disco privado `local` de Laravel y el directorio `carpetas-funcionarias/{uuid}`. La carpeta lógica puede estar vacía. El piloto ofrece el listado y el detalle sin rutas de carga o descarga de documentos.

## Pruebas sintéticas

```powershell
php vendor/phpunit/phpunit/phpunit tests/Feature/CarpetasFuncionariasTest.php tests/Feature/FuncionarioConsultaApiTest.php
```

La prueba concurrente abre dos procesos HTTP contra la misma base sintética y sincroniza ambas peticiones justo antes del primer INSERT. Comprueba un `201`, un `200`, el mismo UUID, una carpeta y dos vínculos. Por defecto usa SQLite temporal. Para repetirla en una instancia MySQL temporal de loopback, configura `SGA_CARPETAS_TEST_MYSQL_PORT` con su puerto alto y ejecuta la prueba filtrando por `test_dos_peticiones_simultaneas`. La prueba genera un esquema sintético nuevo, comprueba la recuperación ante DDL incompleto y verifica los nombres de índices y restricciones en `SHOW CREATE TABLE`.
