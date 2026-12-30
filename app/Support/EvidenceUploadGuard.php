<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Pastikan semua file bukti form Driver/Entertainment/Medical benar-benar
 * sampai sebelum ada yang disimpan (Travel punya pengecekan yang sama di
 * TravelReimbursementController). PHP membuang file ke-(max_file_uploads + 1)
 * dst. tanpa error, sehingga baris tersimpan tanpa bukti.
 */
class EvidenceUploadGuard
{
    /** Jenis file bukti yang diterima semua modul, dibaca dari isi file. */
    public const ALLOWED_MIMES = [
        'image/jpeg', 'image/pjpeg', 'image/png', 'application/pdf',
    ];

    public static function assertComplete(Request $request): void
    {
        $received = 0;
        foreach (['file', 'proof', 'attachments'] as $field) {
            $files = [$request->file($field)];
            array_walk_recursive($files, function ($file) use (&$received) {
                if ($file instanceof UploadedFile) {
                    self::failOnRejectedUpload($file);
                    self::failOnWrongType($file);
                    $received++;
                }
            });
        }

        // Diisi reimbursement-driver-upload.js saat submit.
        $expected = (int) $request->input('attachments_expected', 0);
        if ($received >= $expected) {
            return;
        }

        $limit = (int) ini_get('max_file_uploads');
        throw ValidationException::withMessages([
            'evidence' => [
                'Only ' . $received . ' of ' . $expected . ' uploaded files reached the server'
                . ($limit > 0 ? ' (the server accepts at most ' . $limit . ' files per submission)' : '')
                . ', so nothing was saved. Remove some files, save as DRAFT, then add the rest from the draft.',
            ],
        ]);
    }

    /** Browser hanya menyaring lewat accept="...", yang bisa dilewati dengan memilih "semua file". */
    private static function failOnWrongType(UploadedFile $file): void
    {
        if (in_array((string) $file->getMimeType(), self::ALLOWED_MIMES, true)) {
            return;
        }

        throw ValidationException::withMessages([
            'file' => ['Tipe file bukti harus JPG, PNG, atau PDF. File "' . $file->getClientOriginalName() . '" ('
                . $file->getMimeType() . ') tidak disimpan.'],
        ]);
    }

    /** File yang ditolak PHP sendiri tetap datang sebagai UploadedFile dengan isValid() false. */
    private static function failOnRejectedUpload(UploadedFile $file): void
    {
        $error = $file->getError();
        if ($error === UPLOAD_ERR_OK) {
            return;
        }

        $name = $file->getClientOriginalName();
        $message = in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'File bukti "' . $name . '" ditolak server karena melebihi batas ukuran upload ('
                . ini_get('upload_max_filesize') . ') dan tidak disimpan. Perkecil file lalu unggah ulang.'
            : 'File bukti "' . $name . '" gagal diunggah (kode error ' . $error
                . ') dan tidak disimpan. Silakan unggah ulang.';

        throw ValidationException::withMessages(['file' => [$message]]);
    }
}
