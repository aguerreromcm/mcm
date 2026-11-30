# Acceso a las fotos de pagos en S3

Hay un solo bucket. Hoy es de pruebas y, cuando se libere la webapp, será el de producción. El código es el mismo en todos los entornos; el acceso depende de la clave y el secreto en `configuracion.ini`:

| Entorno | Clave y secreto en `configuracion.ini` | Acceso a S3 |
|---|---|---|
| Servidor físico de pruebas y equipo de desarrollo | Los dos tienen valor | Usuario de pruebas, de solo lectura. **Es temporal** |
| Instancia de producción de mcm | Los dos están vacíos | Rol de la instancia |

Si solo uno tiene valor, las fotos de S3 muestran un error y no se usan otras credenciales.

**La clave debe quedar desactivada antes de que el bucket reciba fotos de producción** (sección 4). No vence sola y, si sigue activa, permitiría leer comprobantes reales desde los equipos de pruebas.

Guarde la clave **solo** en `configuracion.ini`. Nunca la ponga en `configuracion_requerida.ini` (ese archivo está en Git), en el código, en variables de entorno, en chats ni en correos.

## 1. Crear la clave

Lo hace quien administra la cuenta de AWS:

1. Crear en IAM un usuario **sin acceso a la consola**, por ejemplo `mcm-fotos-pruebas`.
2. Darle como único permiso `politica-lectura.json`, con el nombre del bucket en lugar de `NOMBRE-DEL-BUCKET`. Solo permite leer `pagos/`; no permite listar, escribir ni borrar. No lo agregue a grupos.
3. Crear **una** clave de acceso y entregarla por un medio seguro.

Si el bucket usa cifrado SSE-KMS, el usuario también necesita `kms:Decrypt` sobre esa llave. Con SSE-S3 no hace falta.

## 2. Configurar y probar en cada equipo

Siga estos pasos en el equipo de desarrollo y en el servidor físico de pruebas:

1. Compruebe desde la carpeta `mcm` que Git ignora el archivo. Debe aparecer su ruta:

   ```powershell
   git check-ignore backend/App/config/configuracion.ini
   ```

2. Compruebe que el sitio web publique solo `backend/public` y que el servidor pueda conectarse a S3 por HTTPS (puerto 443). En el servidor de pruebas, solo deben poder leer `configuracion.ini` quien lo administra y el usuario que ejecuta PHP.
3. Agregue estos cuatro valores a `backend/App/config/configuracion.ini` **al mismo tiempo**:

   ```ini
   [fotos_s3]
   FOTOS_S3_BUCKET            = NOMBRE-DEL-BUCKET
   FOTOS_S3_REGION            = REGION-DEL-BUCKET
   FOTOS_S3_ACCESS_KEY_ID     = CLAVE
   FOTOS_S3_SECRET_ACCESS_KEY = SECRETO
   ```

   Si ya existen la sección o algunos valores, complételos; no los repita. No hace falta reiniciar Apache ni el contenedor.
4. En Pagos App, abra el comprobante de un pago que tenga `FOTO_RUTA`.

## 3. Qué activa S3

S3 se activa cuando `FOTOS_S3_BUCKET` y `FOTOS_S3_REGION` tienen valor; **la clave no lo activa**. Desde ese momento, si un pago tiene `FOTO_RUTA` y S3 falla, se muestra un error **aunque la foto siga en `FOTO`**.

Para volver a usar `FOTO` mientras exista, deje vacíos el bucket y la región. Los pagos que solo tengan `FOTO_RUTA` no mostrarán su foto hasta que S3 se active de nuevo.

## 4. Al liberar la webapp

1. **Antes de que el bucket reciba fotos de producción,** desactive la clave en IAM y compruebe que una foto con `FOTO_RUTA` ya no abra en el servidor de pruebas ni en el equipo de desarrollo. Después, borre la clave en IAM y deje vacíos la clave y el secreto en el `configuracion.ini` de los dos equipos. **Vaciarlos no basta:** la clave sigue activa hasta que se desactiva en IAM. Desde ese momento, no podrán ver fotos de S3 hasta que se defina el mecanismo final de pruebas.
2. Agregue al rol **que ya tiene** la instancia de mcm el permiso de `politica-lectura.json`, con el nombre del bucket. Una instancia admite un solo rol: no lo reemplace, porque otros procesos podrían perder sus permisos. Si no tiene rol, se puede asignar uno sin detenerla. Si el bucket usa SSE-KMS, el rol también necesita `kms:Decrypt`. Todo lo que corre en la instancia podrá usar estos permisos.
3. Compruebe que la instancia no tenga otras credenciales, porque **se usan antes que el rol**:
   - `FOTOS_S3_ACCESS_KEY_ID` y `FOTOS_S3_SECRET_ACCESS_KEY` deben estar vacías en `configuracion.ini`. **No copie a producción el `configuracion.ini` de pruebas:** mientras la clave siga activa, se usaría en lugar del rol sin mostrar ningún error.
   - PHP no debe tener variables `AWS_*`, y el usuario que lo ejecuta no debe tener archivos `.aws/credentials` ni `.aws/config`.
4. Mantenga IMDSv2 obligatorio. Si PHP corre en un contenedor, use 2 como límite de saltos (*hop limit*).
5. Compruebe la lectura en el mismo entorno y con el mismo usuario que PHP. Use una foto sin datos personales cuya llave empiece con `pagos/` y borre el archivo descargado al terminar.
6. **Solo después,** ponga el bucket y la región en el `configuracion.ini` de la instancia y abra una foto en Pagos App.

## 5. Antes de eliminar `FOTO`

Compruebe lo siguiente **en cada base**:

- [ ] S3 está activo y las fotos abren en el servidor de mcm que usa esa base.
- [ ] Esta consulta devuelve **0**:

  ```sql
  SELECT COUNT(*) FROM PAGOSDIA WHERE FOTO IS NOT NULL AND FOTO_RUTA IS NULL;
  ```

- [ ] El equipo de la webapp confirmó que todas las fotos migradas están completas en S3. La consulta no lo comprueba.
- [ ] Ningún otro sistema ni objeto de la base usa `FOTO`.

## 6. Errores frecuentes

El registro de PHP muestra la causa, pero no la clave.

| Qué aparece | Causa probable |
|---|---|
| `FOTOS_S3_ACCESS_KEY_ID y FOTOS_S3_SECRET_ACCESS_KEY deben tener valor las dos o quedar vacías` | Solo una tiene valor en `configuracion.ini` |
| `CredentialsException` | No se encontraron credenciales. En pruebas, la clave y el secreto están vacíos; en producción, la instancia no tiene rol o PHP no puede obtenerlo |
| `cURL error 60` | PHP no pudo validar el certificado de AWS. Si `curl.cainfo` está vacío, guarde el [paquete oficial de certificados](https://curl.se/docs/caextract.html) fuera de las carpetas web, ponga su ruta absoluta en `curl.cainfo` y `openssl.cafile` del `php.ini` que usa Apache y reinicie Apache. Si ya tiene una ruta, revise ese archivo antes de cambiarla. **No desactive la verificación de certificados** |
| `cURL error 77` | La ruta de `curl.cainfo` es incorrecta o PHP no puede leer el archivo |
| `InvalidAccessKeyId` | La clave es incorrecta, o se desactivó o borró |
| `SignatureDoesNotMatch` | El secreto está incompleto o es incorrecto |
| `AccessDenied` (403) en todas las fotos | Falta el permiso, el nombre del bucket no coincide o algo bloquea el acceso: la política del bucket, una SCP o un límite de permisos (*permissions boundary*) |
| `AccessDenied` (403) en algunas fotos | Lo más probable es que la foto no exista en el bucket. Como no hay permiso para listar, S3 también responde 403 en ese caso |

## Referencias

- [Administrar claves de acceso: crear, desactivar y borrar](https://docs.aws.amazon.com/IAM/latest/UserGuide/access-keys-admin-managed.html)
- [Permisos en la misma cuenta](https://docs.aws.amazon.com/IAM/latest/UserGuide/access_policies_identity-vs-resource.html)
- [Asignar un rol a una instancia](https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/attach-iam-role.html)
- [Metadatos de la instancia desde un contenedor](https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/instancedata-data-retrieval.html)
