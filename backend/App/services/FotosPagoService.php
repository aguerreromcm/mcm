<?php

namespace App\services;

defined("APPPATH") or die("Access denied");

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Core\App;

/**
 * Reads payment photos from the private S3 bucket written by the webapp API.
 *
 * Object keys come from PAGOSDIA.FOTO_RUTA and are used as is. Test servers set an
 * access key in configuracion.ini; without it, the AWS SDK default chain is used
 * (the instance role in production). Credentials must never be stored in the code.
 */
class FotosPagoService
{
    /** The read policy of the bucket only covers this prefix. */
    const PREFIJO = 'pagos/';

    private static $cliente = null;
    private static $bucket = null;

    /**
     * False until this server has the bucket, the region and the AWS SDK.
     * It does not contact S3: once enabled, read failures are reported, not hidden.
     */
    public static function habilitado()
    {
        return self::$cliente !== null || self::motivoDeshabilitado() === null;
    }

    /**
     * Returns the photo bytes.
     *
     * @param string $llave value of PAGOSDIA.FOTO_RUTA, never a request parameter
     * @throws FotoNoDisponibleException
     */
    public static function leer($llave)
    {
        if (!is_string($llave)) {
            throw new FotoNoDisponibleException('Fotos: FOTO_RUTA no es texto');
        }

        if (strpos($llave, self::PREFIJO) !== 0) {
            throw new FotoNoDisponibleException("Foto $llave: FOTO_RUTA inesperada");
        }

        try {
            $cliente = self::cliente();
            $objeto = $cliente->getObject(['Bucket' => self::$bucket, 'Key' => $llave]);
            $contenido = (string) $objeto['Body'];
        } catch (FotoNoDisponibleException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // CredentialsException does not extend AwsException, so every failure is handled here
            throw new FotoNoDisponibleException("Foto $llave: " . self::detalle($e), 0, $e);
        }

        if (self::tipoImagen($contenido) === null) {
            throw new FotoNoDisponibleException("Foto $llave: el objeto de S3 no es una imagen admitida");
        }

        return $contenido;
    }

    /** MIME type detected from the content, or null when it is not a supported image. */
    public static function tipoImagen($contenido)
    {
        if (substr($contenido, 0, 4) === "\x89PNG") return 'image/png';
        if (substr($contenido, 0, 2) === "\xFF\xD8") return 'image/jpeg';
        if (in_array(substr($contenido, 0, 6), ['GIF87a', 'GIF89a'], true)) return 'image/gif';
        if (substr($contenido, 0, 4) === 'RIFF' && substr($contenido, 8, 4) === 'WEBP') return 'image/webp';
        return null;
    }

    /** Replaces the S3 client and bucket (used by functional checks). */
    public static function usarCliente($cliente, $bucket)
    {
        self::$cliente = $cliente;
        self::$bucket = $bucket;
    }

    /** Created on first use: photos stored in the database do not depend on AWS. */
    private static function cliente()
    {
        if (self::$cliente !== null) return self::$cliente;

        $motivo = self::motivoDeshabilitado();
        if ($motivo !== null) throw new FotoNoDisponibleException($motivo);

        require_once self::autoload();

        $config = App::getConfig();
        self::usarCliente(new S3Client([
            'version' => 'latest',
            'region' => $config['FOTOS_S3_REGION'],
            'retries' => 1,
            'http' => ['connect_timeout' => 3, 'timeout' => 10],
        ] + self::credenciales($config)), $config['FOTOS_S3_BUCKET']);

        return self::$cliente;
    }

    /**
     * S3Client option with the access key from configuracion.ini, or empty to use the SDK default chain.
     * An incomplete key is an error: using other credentials would hide it.
     */
    private static function credenciales($config)
    {
        $id = trim($config['FOTOS_S3_ACCESS_KEY_ID'] ?? '');
        $secreto = trim($config['FOTOS_S3_SECRET_ACCESS_KEY'] ?? '');

        if ($id === '' && $secreto === '') return [];

        if ($id === '' || $secreto === '') {
            throw new FotoNoDisponibleException('Fotos: FOTOS_S3_ACCESS_KEY_ID y FOTOS_S3_SECRET_ACCESS_KEY deben tener valor las dos o quedar vacías en configuracion.ini');
        }

        return ['credentials' => ['key' => $id, 'secret' => $secreto]];
    }

    private static function motivoDeshabilitado()
    {
        $config = App::getConfig();
        if (($config['FOTOS_S3_BUCKET'] ?? '') === '' || ($config['FOTOS_S3_REGION'] ?? '') === '') {
            return 'Fotos: faltan FOTOS_S3_BUCKET o FOTOS_S3_REGION en configuracion.ini';
        }

        return is_file(self::autoload()) ? null : 'Fotos: falta el SDK de AWS en backend/libs/aws';
    }

    private static function autoload()
    {
        return dirname(APPPATH) . '/libs/aws/vendor/autoload.php';
    }

    private static function detalle(\Throwable $e)
    {
        if (!$e instanceof AwsException) return get_class($e) . ': ' . $e->getMessage();

        return sprintf(
            'S3 respondió %s (HTTP %s): %s',
            $e->getAwsErrorCode() ?? 'sin código',
            $e->getStatusCode() ?? 'sin respuesta',
            $e->getAwsErrorMessage() ?? $e->getMessage()
        );
    }
}
