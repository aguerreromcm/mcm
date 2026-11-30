<?php

namespace App\services;

defined("APPPATH") or die("Access denied");

/**
 * The photo could not be read (S3, configuration or database failure).
 * It never means that the payment has no photo.
 */
class FotoNoDisponibleException extends \RuntimeException
{
}
