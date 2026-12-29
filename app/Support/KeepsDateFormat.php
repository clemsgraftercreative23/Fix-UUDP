<?php

namespace App\Support;

use DateTimeInterface;

/**
 * Sejak Laravel 7 tanggal di JSON menjadi ISO-8601 dalam UTC (mundur 7 jam dari WIB).
 * Halaman dan DataTables di sini membaca format lama "Y-m-d H:i:s".
 */
trait KeepsDateFormat
{
    protected function serializeDate(DateTimeInterface $date)
    {
        return $date->format($this->getDateFormat());
    }
}
