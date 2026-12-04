<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Reimbursement;
use App\TravelType;
use App\User;
use App\TravelTripType;
use App\TravelTripRate;
use App\TravelHotelCondition;
use App\ReimbursementAttachment;
use App\ReimbursementDetail;
use App\ReimbursementTravel;
use App\ReimbursementTravelDetail;
use App\Master_project;
use App\Master_kelompok_kegiatan;
use App\Master_daftar_rencana;
use DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Redirect;
use App\Support\ActivityLogger;
use App\Support\TravelAttachmentResolver;
use App\Support\ExchangeRateParser;
use App\Support\FonnteMessenger;
use App\Support\ReimbursementInquiryNoFilter;
use App\Support\TravelDayTotal;
use App\Support\TruncatedFormInput;

class TravelReimbursementController extends Controller
{
    /**
     * Evidence upload limits.
     *
     * The create page advertises "Supported file: JPG, PNG, PDF (Max 10MB)",
     * but nothing used to enforce either rule server-side: the browser's
     * accept="image/*,.pdf" and the dropzone caption were the only checks, and
     * both are trivially bypassed. Keep these in sync with
     * RT_MAX_EVIDENCE_MB in resources/views/reimbursement-travel/create.blade.php.
     *
     * Note PHP's own upload_max_filesize must be at least this large, or large
     * uploads fail earlier with a generic error instead of this message.
     */
    private const MAX_EVIDENCE_MB = 10;
    private const MAX_EVIDENCE_BYTES = self::MAX_EVIDENCE_MB * 1024 * 1024;
    private const ALLOWED_EVIDENCE_MIMES = [
        'image/jpeg', 'image/pjpeg', 'image/png', 'application/pdf',
    ];

    /** OCR read results keyed by spl_object_id(UploadedFile), populated by extractReceiptInvoiceNumber(). */
    private array $ocrResultsByFileId = [];

    /**
     * Per-file "Invoice / Receipt" vs "Supporting Proof" choice, keyed by
     * spl_object_id(UploadedFile) exactly like $ocrResultsByFileId above.
     *
     * Carried on the file object rather than threaded through
     * appendUploadedAttachments()' signature so that every one of its call
     * sites (day-level, row-level, edit, bulk-day) persists the type without
     * each having to pass it along -- the ones that never set it simply keep
     * the 'invoice' default, which is how all evidence behaved before.
     */
    private array $docTypesByFileId = [];

    /** Evidence that supports the activity (emailed confirmation, ticket, assignment letter) rather than being the receipt the amount is claimed from -- never OCR'd. */
    private const DOC_TYPE_PROOF = 'proof';

    /** The Invoice/Receipt a claimed amount comes from -- the file OCR reads. */
    private const DOC_TYPE_INVOICE = 'invoice';

    /** Normalizes a submitted file_types[] entry to one of the two supported doc types. */
    private function normalizeDocType($raw): string
    {
        return strtolower(trim((string) $raw)) === self::DOC_TYPE_PROOF
            ? self::DOC_TYPE_PROOF
            : self::DOC_TYPE_INVOICE;
    }

    /** Remembers $file's doc type so appendUploadedAttachments() can persist it onto the attachment row. */
    private function rememberDocType(UploadedFile $file, $raw): string
    {
        $docType = $this->normalizeDocType($raw);
        $this->docTypesByFileId[spl_object_id($file)] = $docType;

        return $docType;
    }

    /**
     * Applies the edit form's per-file Invoice-vs-Proof corrections to
     * already-stored attachments: [attachment id => 'invoice'|'proof'], posted
     * as reimburse[i][keep_attachment_doc_types] alongside each kept file's id.
     *
     * Scoped to $reimbursementId so a tampered payload cannot relabel another
     * submission's evidence, and only writes when the value actually changed.
     */
    private function applyKeptAttachmentDocTypes($rawMap, int $reimbursementId): void
    {
        if (!is_array($rawMap) || empty($rawMap) || $reimbursementId <= 0 || !$this->attachmentTableReady()) {
            return;
        }

        $wanted = [];
        foreach ($rawMap as $attachmentId => $rawDocType) {
            $attachmentId = (int) $attachmentId;
            if ($attachmentId > 0) {
                $wanted[$attachmentId] = $this->normalizeDocType($rawDocType);
            }
        }

        if (empty($wanted)) {
            return;
        }

        $stored = ReimbursementAttachment::whereIn('id', array_keys($wanted))
            ->where('reimbursement_id', $reimbursementId)
            ->get(['id', 'doc_type']);

        foreach ($stored as $attachment) {
            $docType = $wanted[(int) $attachment->id];
            if ($this->normalizeDocType($attachment->doc_type ?? null) === $docType) {
                continue;
            }
            $attachment->doc_type = $docType;
            $attachment->save();
        }
    }

    /** The doc type recorded for $file, defaulting to Invoice/Receipt when nothing tagged it. */
    private function docTypeFor(?UploadedFile $file): string
    {
        if (!$file) {
            return self::DOC_TYPE_INVOICE;
        }

        return $this->docTypesByFileId[spl_object_id($file)] ?? self::DOC_TYPE_INVOICE;
    }

    private function attachmentTableReady(): bool
    {
        return Schema::hasTable('reimbursement_attachments');
    }

    /**
     * Whether the allowance_only column exists yet.
     *
     * Same guard as attachmentTableReady(): the app must keep working on an
     * environment where its migration has not been run, falling back to the
     * old derived value instead of failing on an unknown column. Cached per
     * request because a day loop asks once per row.
     */
    private function allowanceOnlyColumnReady(): bool
    {
        static $ready = null;
        if ($ready === null) {
            $ready = Schema::hasColumn('reimbursement_travel', 'allowance_only');
        }

        return $ready;
    }

    private function resolveListkasbankName($kode): string
    {
        if ($kode === null || $kode === '') {
            return '';
        }

        $nama = DB::table('listkasbank')
            ->where('kode_kasbank', (string) $kode)
            ->value('nama_list');

        return $nama !== null ? (string) $nama : (string) $kode;
    }

    /**
     * JS often builds URLs as "...start=null&end=null" (string) when Vue date range is unset.
     */
    private function sanitizeTravelPrintQueryDate($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);
        if ($s === '' || strtolower($s) === 'null') {
            return null;
        }
        return $s;
    }

    /**
     * @param \Illuminate\Support\Collection|\Illuminate\Database\Eloquent\Collection $rows
     */
    private function travelPrintPeriodLabels($request, $rows): array
    {
        $start = $this->sanitizeTravelPrintQueryDate($request->input('start'));
        $end = $this->sanitizeTravelPrintQueryDate($request->input('end'));

        if ($start !== null || $end !== null) {
            return [
                'start_date' => $start ?? '—',
                'end_date' => $end ?? '—',
            ];
        }

        if ($rows->isEmpty()) {
            return ['start_date' => '—', 'end_date' => '—'];
        }

        $dates = $rows->pluck('created_at')->filter();
        if ($dates->isEmpty()) {
            return ['start_date' => '—', 'end_date' => '—'];
        }

        $min = $dates->min();
        $max = $dates->max();
        $fmt = function ($dt) {
            try {
                return \Carbon\Carbon::parse($dt)->format('Y-m-d');
            } catch (\Throwable $e) {
                return '—';
            }
        };

        return [
            'start_date' => $fmt($min),
            'end_date' => $fmt($max),
        ];
    }

    public function __construct() {
        $this->middleware('auth');
    }

    private function normalizeTripTypeId($value)
    {
        if ($value === null || $value === '' || $value === '0') {
            return 0;
        }

        return $value;
    }
    
    private function resolveNotStayHotelConditionId()
    {
        $hotelConditionId = TravelHotelCondition::whereRaw('LOWER(name) = ?', ['not stay'])->value('id');

        return $hotelConditionId ?: 0;
    }

    private function normalizeHotelConditionId($value, $tripTypeId = null)
    {
        if ((int) $this->normalizeTripTypeId($tripTypeId) === 0) {
            return $this->resolveNotStayHotelConditionId();
        }

        if ($value === null || $value === '' || $value === '0') {
            return $this->resolveNotStayHotelConditionId();
        }

        return $value;
    }

    private function normalizeTravelTime($value, $tripTypeId = null)
    {
        if ((int) $this->normalizeTripTypeId($tripTypeId) === 0) {
            return '00:00:00';
        }

        if ($value === null || $value === '') {
            return '00:00:00';
        }

        return $value;
    }

    /**
     * Gunakan travel id dari tab aktif di form bila valid.
     * Ini mencegah update tersimpan ke tab lain saat action URL stale.
     */
    private function resolveActiveTravelId(Request $request, int $idMain, int $fallbackIdTravel): int
    {
        $activeTravelId = (int) $request->input('active_travel_id', 0);
        if ($activeTravelId > 0) {
            $exists = ReimbursementTravel::where('id', $activeTravelId)
                ->where('reimbursement_id', $idMain)
                ->exists();
            if ($exists) {
                return $activeTravelId;
            }
        }

        return $fallbackIdTravel;
    }

    private function canManageTravelTabs(Reimbursement $reimbursement): bool
    {
        $status = (int) $reimbursement->status;
        $jabatan = (string) auth()->user()->jabatan;

        if ($status === 10) {
            return true;
        }

        if ($status === 0 && in_array($jabatan, ['superadmin', 'admin'], true)) {
            return true;
        }

        if ($status === 0 && $jabatan === 'Direktur Operasional') {
            return auth()->user()->isHeadDeptApproverForSubmitter((int) $reimbursement->id_user);
        }

        if ($status === 1 && in_array($jabatan, ['Finance', 'Finance Supervisor', 'HR', 'HR GA', 'superadmin', 'admin'], true)) {
            return true;
        }

        if ($status === 2 && in_array($jabatan, ['Owner', 'Finance Supervisor', 'superadmin', 'admin'], true)) {
            return true;
        }

        if ($status === 11 && in_array($jabatan, ['Owner', 'Finance Manager', 'superadmin', 'admin'], true)) {
            return true;
        }

        if ($status === 3 && in_array($jabatan, ['Owner', 'Finance Manager', 'superadmin', 'admin'], true)) {
            return true;
        }

        if ($status === 9) {
            $submitterId = (int) $reimbursement->id_user;
            return $submitterId > 0 && $submitterId === (int) auth()->id();
        }

        return false;
    }

    /** Normalisasi input exchange rate ke format desimal DB: 17000.50 (2 desimal). Mendukung 17.883 (=17883) / 139,88 / 16400. */
    private function normalizeExchangeRateValue($value): string
    {
        return ExchangeRateParser::normalizeForStorage($value);
    }

    /**
     * Nilai nominal dari maskMoney / format ID (17.000,50) — logika parse sama dengan kurs.
     */
    private function normalizeTravelMoneyValue($value): float
    {
        return (float) $this->normalizeExchangeRateValue($value);
    }

    /**
     * Nilai kolom amount detail travel: desimal (2 digit), sesuai nominal di bukti/invoice.
     */
    private function normalizeTravelAmountValue($value): float
    {
        return round($this->normalizeTravelMoneyValue($value), 2);
    }

    /** IDR dari amount × kurs; BDC (kartu kredit) dibulatkan 2 desimal. */
    private function computeDetailIdrRate(float $amountValue, float $rateValue, string $currencyCode, string $paymentType): float
    {
        $computed = $amountValue * ($currencyCode === 'IDR' ? 1.0 : $rateValue);

        if (strtoupper(trim($paymentType)) === 'BDC') {
            return round($computed, 2);
        }

        return $computed;
    }

    /** Overseas wajib punya IDR (1) + USD; domestic wajib IDR. */
    private function ensureDefaultTripRates(int $reimbursementId, string $travelType): void
    {
        TravelTripRate::updateOrCreate(
            ['reimbursement_id' => $reimbursementId, 'currency' => 'IDR'],
            ['rate' => 1.00]
        );

        if ($travelType === 'Domestic') {
            return;
        }

        $hasUsd = TravelTripRate::where('reimbursement_id', $reimbursementId)
            ->where('currency', 'USD')
            ->exists();

        if ($hasUsd) {
            return;
        }

        $fallbackRate = 0.0;
        $reimbursement = Reimbursement::find($reimbursementId);
        if ($reimbursement && (float) $reimbursement->usd_rate > 0) {
            $fallbackRate = (float) $reimbursement->usd_rate;
        }

        TravelTripRate::create([
            'reimbursement_id' => $reimbursementId,
            'currency' => 'USD',
            'rate' => $fallbackRate,
        ]);
    }

    private function isCorruptTravelMoney($value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        return (float) $value >= 2147483647.0;
    }

    /** Hitung allowance IDR dari master trip type × kurs reimbursement. */
    private function computeAllowanceInIdr(int $tripTypeId, int $reimbursementId): ?float
    {
        if ($tripTypeId <= 0) {
            return null;
        }

        $trip = TravelTripType::find($tripTypeId);
        if (!$trip) {
            return null;
        }

        $currency = strtoupper(trim((string) ($trip->currency ?? 'IDR')));
        $base = (float) $trip->allowance;

        if ($currency === 'IDR' || $currency === '') {
            return $base;
        }

        $rate = (float) TravelTripRate::where('reimbursement_id', $reimbursementId)
            ->where('currency', $currency)
            ->value('rate');

        if ($rate <= 0) {
            return null;
        }

        return $base * $rate;
    }

    /** Total per hari = allowance IDR + jumlah detail IDR (Cash/BDC). */
    private function recomputeTravelDayTotal(int $travelId): float
    {
        $row = ReimbursementTravel::find($travelId);
        if (!$row) {
            return 0.0;
        }

        $allowance = (float) $row->allowance;
        $detailsSum = (float) ReimbursementTravelDetail::where('reimbursement_travel_id', $travelId)
            ->where('status', 1)
            ->sum('idr_rate');

        return $allowance + $detailsSum;
    }

    private function syncTravelDayTotalAfterDetailsSave(int $travelId): void
    {
        ReimbursementTravel::whereKey($travelId)->update([
            'total' => $this->recomputeTravelDayTotal($travelId),
        ]);
    }

    /** Perbaiki kurs USD/JPY yang tersimpan sebagai desimal (17,88) padahal allowance sudah benar. */
    private function repairTripRatesFromStoredAllowances(int $reimbursementId): void
    {
        $travels = ReimbursementTravel::where('reimbursement_id', $reimbursementId)->get();

        foreach ($travels as $travel) {
            $tripTypeId = (int) ($travel->trip_type_id ?? 0);
            $storedAllowance = (float) ($travel->allowance ?? 0);

            if ($tripTypeId <= 0 || $storedAllowance < 1000) {
                continue;
            }

            $trip = TravelTripType::find($tripTypeId);
            if (!$trip) {
                continue;
            }

            $currency = strtoupper(trim((string) ($trip->currency ?? 'IDR')));
            $baseAllowance = (float) ($trip->allowance ?? 0);

            if ($currency === 'IDR' || $currency === '' || $baseAllowance <= 0) {
                continue;
            }

            $impliedRate = $storedAllowance / $baseAllowance;
            if ($impliedRate < 100) {
                continue;
            }

            $rateRow = TravelTripRate::where('reimbursement_id', $reimbursementId)
                ->where('currency', $currency)
                ->first();

            if (!$rateRow) {
                continue;
            }

            $currentRate = (float) $rateRow->rate;
            if ($currentRate >= 1000) {
                continue;
            }

            if ($impliedRate / max($currentRate, 0.01) >= 50) {
                TravelTripRate::whereKey($rateRow->id)->update([
                    'rate' => ExchangeRateParser::normalizeForStorage((string) $impliedRate),
                ]);
            }
        }
    }

    private function recomputeAllTravelDayTotalsForReimbursement(int $reimbursementId): float
    {
        $travelIds = ReimbursementTravel::where('reimbursement_id', $reimbursementId)->pluck('id');

        foreach ($travelIds as $travelId) {
            $this->syncTravelDayTotalAfterDetailsSave((int) $travelId);
        }

        $nominal = (float) ReimbursementTravel::where('reimbursement_id', $reimbursementId)->sum('total');

        Reimbursement::whereKey($reimbursementId)->update(['nominal_pengajuan' => $nominal]);

        return $nominal;
    }

    /** Perbaiki allowance INT32 overflow di DB & objek yang dikirim ke view. */
    private function repairCorruptTravelAllowance(object $travelRow, int $reimbursementId): void
    {
        if (!$this->isCorruptTravelMoney($travelRow->allowance ?? null)) {
            return;
        }

        $tripTypeId = (int) ($travelRow->trip_type_id ?? 0);
        $computed = $this->computeAllowanceInIdr($tripTypeId, $reimbursementId);
        if ($computed === null) {
            return;
        }

        $travelRow->allowance = $computed;
        ReimbursementTravel::where('id', (int) $travelRow->id)->update(['allowance' => $computed]);
    }

    private function resolveTravelAllowanceForSave(Request $request, int $reimbursementId): float
    {
        $tripTypeId = (int) $this->normalizeTripTypeId($request->trip_type_id);
        $computed = $this->computeAllowanceInIdr($tripTypeId, $reimbursementId);

        if ($computed !== null) {
            return $computed;
        }

        return $this->normalizeTravelMoneyValue($request->allowance ?? '');
    }

    /** Sinkronkan kurs dari form utama (currency_rate[] + rate[]) ke travel_trip_rates. */
    private function syncTripRatesFromMainForm(Request $request, int $reimbursementId): void
    {
        $currencies = $request->input('currency_rate', []);
        $rates = $request->input('rate', []);

        if (!is_array($currencies) || !is_array($rates)) {
            return;
        }

        $count = max(count($currencies), count($rates));
        $hasPayload = false;

        for ($i = 0; $i < $count; $i++) {
            $currency = strtoupper(trim((string) ($currencies[$i] ?? '')));
            $rate = $currency === 'IDR'
                ? '1.00'
                : $this->normalizeExchangeRateValue($rates[$i] ?? '');

            if ($currency === '') {
                continue;
            }

            $hasPayload = true;
            TravelTripRate::updateOrCreate(
                ['reimbursement_id' => $reimbursementId, 'currency' => $currency],
                ['rate' => $rate]
            );
        }

        if (!$hasPayload) {
            return;
        }

        $travelType = Reimbursement::where('id', $reimbursementId)->value('travel_type');
        $this->ensureDefaultTripRates($reimbursementId, (string) ($travelType ?? 'Domestic'));
    }

    /**
     * Throws a readable validation error when PHP itself refused the upload
     * (file bigger than upload_max_filesize, or cut off mid-transfer).
     * Such a file still arrives as an UploadedFile, just with isValid() false.
     */
    private function failOnRejectedUpload($file): void
    {
        if (!$file instanceof UploadedFile) {
            return;
        }

        $error = $file->getError();
        if ($error === UPLOAD_ERR_OK || $error === UPLOAD_ERR_NO_FILE) {
            return;
        }

        $name = $file->getClientOriginalName();
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            $message = 'File bukti "' . $name . '" ditolak server karena melebihi batas ukuran upload ('
                . ini_get('upload_max_filesize') . ') dan tidak disimpan. Perkecil file lalu unggah ulang.';
        } else {
            $message = 'File bukti "' . $name . '" gagal diunggah (kode error ' . $error
                . ') dan tidak disimpan. Silakan unggah ulang.';
        }

        throw \Illuminate\Validation\ValidationException::withMessages(['file' => [$message]]);
    }

    /** Simpan file bukti ke public/images/file_bukti dan kembalikan nama file. */
    private function storeTravelEvidenceFile($file): string
    {
        if (!$file instanceof UploadedFile) {
            return '';
        }

        // Menghindari exception "not uploaded due to an unknown error"
        // saat object upload sudah invalid/terproses ulang.
        // Upload yang ditolak PHP sendiri (upload_max_filesize / post_max_size)
        // dulu dibuang diam-diam di sini: simpan "berhasil" tapi lampirannya
        // tidak ada. Beri tahu user supaya bisa upload ulang.
        $this->failOnRejectedUpload($file);

        if (!$file->isValid()) {
            return '';
        }

        // Batas ukuran yang tertulis di UI ("Max 10MB") sebelumnya tidak
        // pernah ditegakkan di mana pun -- file 11MB tetap diterima.
        // Pengecekan di browser bisa dilewati, jadi penolakan yang
        // sebenarnya harus terjadi di sini.
        // ValidationException::withMessages() dipakai di sini (pola yang sama
        // dengan LoginController) karena membangun ValidationException dari
        // validator kosong menghasilkan HTTP 500 "Whoops", bukan pesan yang
        // terbaca user.
        if ($file->getSize() > self::MAX_EVIDENCE_BYTES) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => ['Ukuran file bukti maksimal '
                    . self::MAX_EVIDENCE_MB . 'MB. File "'
                    . $file->getClientOriginalName() . '" berukuran '
                    . number_format($file->getSize() / 1048576, 1)
                    . 'MB dan tidak disimpan.'],
            ]);
        }

        // Tipe file juga hanya dibatasi di browser lewat accept="image/*,.pdf".
        if (!in_array((string) $file->getMimeType(), self::ALLOWED_EVIDENCE_MIMES, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => ['Tipe file bukti harus JPG, PNG, atau PDF. File "'
                    . $file->getClientOriginalName() . '" ('
                    . $file->getMimeType() . ') tidak disimpan.'],
            ]);
        }

        $targetDir = public_path('images/file_bukti');
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0755, true);
        }

        $filename = \App\Support\EvidenceFileNaming::generateFilename(
            (string) $file->getMimeType(),
            (string) $file->getClientOriginalExtension()
        );
        $file->move($targetDir, $filename);

        return $filename;
    }

    private function buildAttachmentPayload(int $reimbursementId, string $module, string $detailType, int $detailId, string $storedFile, ?UploadedFile $uploadedFile = null, ?string $fileHash = null): array
    {
        $originalName = $storedFile;
        $mimeType = null;
        $fileSize = 0;

        if ($uploadedFile) {
            try {
                $candidateName = (string) $uploadedFile->getClientOriginalName();
                if ($candidateName !== '') {
                    $originalName = $candidateName;
                }
            } catch (\Throwable $e) {
                // ignore, fallback to stored filename
            }

            try {
                $mimeType = $uploadedFile->getClientMimeType();
            } catch (\Throwable $e) {
                $mimeType = null;
            }

            try {
                $sizeCandidate = $uploadedFile->getSize();
                $fileSize = is_numeric($sizeCandidate) ? (int) $sizeCandidate : 0;
            } catch (\Throwable $e) {
                $fileSize = 0;
            }

            if ($fileSize <= 0) {
                try {
                    $realPath = $uploadedFile->getRealPath();
                    if ($realPath && is_file($realPath)) {
                        $fileSize = (int) (filesize($realPath) ?: 0);
                    }
                } catch (\Throwable $e) {
                    $fileSize = 0;
                }
            }
        }

        $ocrResult = $uploadedFile ? ($this->ocrResultsByFileId[spl_object_id($uploadedFile)] ?? null) : null;

        return [
            'reimbursement_id' => $reimbursementId,
            'module' => $module,
            'detail_type' => $detailType,
            'detail_id' => $detailId,
            'file_name' => $storedFile,
            'original_name' => $originalName,
            'doc_type' => $this->docTypeFor($uploadedFile),
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'file_hash' => $fileHash,
            'ocr_status' => $ocrResult['status'] ?? null,
            'ocr_extracted_no_invoice' => $ocrResult['extracted_no_invoice'] ?? null,
            'ocr_extracted_amount' => $ocrResult['extracted_amount'] ?? null,
            'ocr_message' => $ocrResult['message'] ?? null,
            'ocr_checked_at' => $ocrResult !== null ? now() : null,
            'created_by' => auth()->id(),
        ];
    }

    private function appendUploadedAttachments(int $reimbursementId, string $module, string $detailType, int $detailId, array $uploadedFiles): array
    {
        $names = [];
        if (!$this->attachmentTableReady()) {
            return $names;
        }
        foreach ($uploadedFiles as $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }
            // Hash before move(): storeTravelEvidenceFile() relocates the
            // temp upload, after which its real path is no longer readable.
            $hash = $this->hashUploadedFile($file);
            $stored = $this->storeTravelEvidenceFile($file);
            if ($stored === '') {
                continue;
            }
            ReimbursementAttachment::create(
                $this->buildAttachmentPayload($reimbursementId, $module, $detailType, $detailId, $stored, $file, $hash)
            );
            $names[] = $stored;
        }

        return $names;
    }

    private function getUploadedFilesByRow(Request $request, int $rowIndex): array
    {
        $files = [];
        $seen = [];
        $appendFile = static function ($candidate) use (&$files, &$seen): void {
            if (!$candidate instanceof UploadedFile) {
                return;
            }
            // Bisa terjadi object file yang sama masuk dari beberapa input.
            // Jika diproses dua kali, move() kedua dapat gagal.
            $objectId = spl_object_id($candidate);
            if (isset($seen[$objectId])) {
                return;
            }
            $seen[$objectId] = true;
            $files[] = $candidate;
        };

        $legacyFile = data_get($request->file('file'), $rowIndex);
        $appendFile($legacyFile);

        $legacyProof = data_get($request->file('proof'), $rowIndex);
        $appendFile($legacyProof);

        $batch = data_get($request->file('attachments'), $rowIndex);
        if ($batch instanceof UploadedFile) {
            $appendFile($batch);
        } elseif (is_array($batch)) {
            foreach ($batch as $f) {
                $appendFile($f);
            }
        }

        return $files;
    }

    private function ensureLegacyAttachmentMigrated(int $reimbursementId, string $module, string $detailType, int $detailId, string $legacyFile): void
    {
        if (!$this->attachmentTableReady()) {
            return;
        }
        $legacyFile = trim($legacyFile);
        if ($legacyFile === '' || $detailId <= 0) {
            return;
        }

        $exists = ReimbursementAttachment::where('detail_type', $detailType)
            ->where('detail_id', $detailId)
            ->where('file_name', $legacyFile)
            ->exists();

        if ($exists) {
            return;
        }

        ReimbursementAttachment::create(
            $this->buildAttachmentPayload($reimbursementId, $module, $detailType, $detailId, $legacyFile)
        );
    }

    /** Pulihkan lampiran yang masih ada di DB/disk tapi terhubung ke detail_id lama. */
    private function repairOrphanedTravelAttachmentsForReimbursement(int $reimbursementId): void
    {
        TravelAttachmentResolver::repairForReimbursement($reimbursementId);
    }

    private function syncAttachmentsFromPreviousDetail(Request $request, int $rowIndex, int $reimbursementId, string $module, string $detailType, int $oldDetailId, int $newDetailId, string $legacyEvidence = ''): array
    {
        if (!$this->attachmentTableReady()) {
            $uploaded = $this->getUploadedFilesByRow($request, $rowIndex);
            if (!empty($uploaded)) {
                $first = $this->storeTravelEvidenceFile($uploaded[0]);
                return $first === '' ? [] : [$first];
            }
            $legacyEvidence = trim((string) $legacyEvidence);
            return $legacyEvidence === '' ? [] : [$legacyEvidence];
        }

        $keptFileNames = [];

        $hasKeepField = $request->has('keep_attachment_ids_present.' . $rowIndex)
            || $request->has('keep_attachment_ids.' . $rowIndex);
        $keepIds = $hasKeepField
            ? collect((array) data_get($request->input('keep_attachment_ids', []), $rowIndex, []))
                ->map(function ($v) { return (int) $v; })
                ->filter(function ($v) { return $v > 0; })
                ->values()
            : null;

        if ($oldDetailId > 0) {
            $this->ensureLegacyAttachmentMigrated($reimbursementId, $module, $detailType, $oldDetailId, $legacyEvidence);
        }

        if ($keepIds !== null) {
            // Ambil lampiran langsung dari ID yang dikirim form — tidak bergantung id_detail lama
            // (hindari lampiran hilang saat draft/tab switch menimpa id_detail).
            $oldAttachments = $keepIds->isEmpty()
                ? collect()
                : ReimbursementAttachment::where('detail_type', $detailType)
                    ->whereIn('id', $keepIds->all())
                    ->orderBy('id')
                    ->get();
        } elseif ($oldDetailId > 0) {
            $oldAttachments = ReimbursementAttachment::where('detail_type', $detailType)
                ->where('detail_id', $oldDetailId)
                ->orderBy('id')
                ->get();
        } else {
            $oldAttachments = collect();
        }

        if ($oldAttachments->isNotEmpty()) {
            foreach ($oldAttachments as $attachment) {
                ReimbursementAttachment::create([
                    'reimbursement_id' => $reimbursementId,
                    'module' => $module,
                    'detail_type' => $detailType,
                    'detail_id' => $newDetailId,
                    'file_name' => $attachment->file_name,
                    'original_name' => $attachment->original_name,
                    // Kept files are re-inserted against the new detail row, so the
                    // Invoice-vs-Proof choice has to travel with them -- otherwise
                    // every edit silently demoted a stored proof back to an invoice.
                    'doc_type' => $this->normalizeDocType($attachment->doc_type ?? null),
                    'mime_type' => $attachment->mime_type,
                    'file_size' => (int) $attachment->file_size,
                    'created_by' => auth()->id(),
                ]);
                $keptFileNames[] = (string) $attachment->file_name;
            }
        }

        $newFiles = $this->appendUploadedAttachments(
            $reimbursementId,
            $module,
            $detailType,
            $newDetailId,
            $this->getUploadedFilesByRow($request, $rowIndex)
        );

        return array_values(array_filter(array_merge($keptFileNames, $newFiles)));
    }

    /**
     * @return array{save: bool, save_draft: bool, save_item: bool, save_again: bool}
     */
    private function parseTravelFormActions(): array
    {
        $postKeys = is_array($_POST ?? null) ? array_keys($_POST) : [];

        return [
            'save' => in_array('save', $postKeys, true),
            'save_draft' => in_array('save_draft', $postKeys, true),
            'save_item' => in_array('save_item', $postKeys, true),
            'save_again' => in_array('save_again', $postKeys, true),
        ];
    }

    /**
     * Tanpa tombol aksi eksplisit, jangan anggap submit pada reject/draft.
     *
     * @param array{save: bool, save_draft: bool, save_item: bool, save_again: bool} $actions
     */
    private function applyTravelFormActionFallback(int $currentStatus, array $actions): array
    {
        if ($actions['save'] || $actions['save_draft'] || $actions['save_item'] || $actions['save_again']) {
            return $actions;
        }

        if ($currentStatus === 9 || $currentStatus === 10) {
            $actions['save_draft'] = true;
        } else {
            $actions['save'] = true;
        }

        return $actions;
    }

    /** Draft / tambah tab baru: boleh data belum lengkap. */
    private function travelItemAllowIncompleteForm(): bool
    {
        $isDraftOrNewTab = isset($_POST['save_draft']) || isset($_POST['save_item']);
        if ($isDraftOrNewTab) {
            return true;
        }

        // Improvement UX: di halaman update item, baris cost type pertama bisa dihapus.
        // Maka aksi "UPDATE" (name=save) tidak boleh gagal hanya karena tidak ada cost type terisi.
        $path = request()->path();
        $isUpdateItemPath =
            strpos($path, 'reimbursement-travel/update-item/') === 0 ||
            strpos($path, 'reimbursement-travel/update-item-reject/') === 0;
        $isPlainUpdateSave =
            isset($_POST['save']) &&
            !isset($_POST['save_again']) &&
            !isset($_POST['save_owner']) &&
            !isset($_POST['save_finance']) &&
            !isset($_POST['edit_owner']) &&
            !isset($_POST['edit_finance']);

        if ($isUpdateItemPath && (isset($_POST['edit_finance']) || isset($_POST['edit_owner']))) {
            return true;
        }

        return $isUpdateItemPath && $isPlainUpdateSave;
    }

    /**
     * @return array{status: int, notif: string, sendSubmissionNotifications: bool}
     */
    private function resolveTravelItemSaveStatus(int $currentStatus, array $actions): array
    {
        $isSave = (bool) ($actions['save'] ?? false);
        $isSaveDraft = (bool) ($actions['save_draft'] ?? false);
        $isSaveItem = (bool) ($actions['save_item'] ?? false);
        $isSaveAgain = (bool) ($actions['save_again'] ?? false);
        $keepProgressStatus = ($currentStatus > 0 && $currentStatus !== 9 && $currentStatus !== 10);

        if ($isSaveAgain) {
            return [
                'status' => 0,
                'notif' => 'Reimbursement Successfully Submitted Again',
                'sendSubmissionNotifications' => true,
            ];
        }

        if ($isSaveDraft) {
            return [
                'status' => 10,
                'notif' => 'Reimbursement Successfully Saved as Draft',
                'sendSubmissionNotifications' => false,
            ];
        }

        if ($isSaveItem) {
            return [
                'status' => $currentStatus === 9 ? 9 : ($keepProgressStatus ? $currentStatus : 10),
                'notif' => 'redirect',
                'sendSubmissionNotifications' => false,
            ];
        }

        if ($isSave) {
            if ($currentStatus === 9) {
                return [
                    'status' => 10,
                    'notif' => 'Reimbursement Successfully Saved as Draft',
                    'sendSubmissionNotifications' => false,
                ];
            }

            if ($currentStatus === 10) {
                return [
                    'status' => 0,
                    'notif' => 'Reimbursement Successfully Submitted',
                    'sendSubmissionNotifications' => true,
                ];
            }

            if ($currentStatus === 0 || $keepProgressStatus) {
                return [
                    'status' => $currentStatus,
                    'notif' => 'Reimbursement Successfully Updated',
                    'sendSubmissionNotifications' => false,
                ];
            }

            return [
                'status' => 0,
                'notif' => 'Reimbursement Successfully Submitted',
                'sendSubmissionNotifications' => true,
            ];
        }

        return [
            'status' => $currentStatus,
            'notif' => 'Reimbursement Successfully Updated',
            'sendSubmissionNotifications' => false,
        ];
    }

    /** Validasi form item travel (simpan/update); cegah field kosong yang memicu error DB. */
    private function validateTravelReimbursementItemRequest(Request $request, bool $allowIncomplete): void
    {
        $base = [
            'travel_type' => 'nullable|string|max:32',
            'remark' => 'nullable|string|max:500',
        ];

        if ($allowIncomplete) {
            $rules = array_merge($base, [
                'date' => 'nullable|date',
                'purpose' => 'nullable|string|max:500',
                'reimbursement_department_id' => 'nullable|integer',
                'currency' => 'nullable|array',
                'cost_type_id' => 'nullable|array',
                'nominal_pengajuan' => 'nullable|string|max:80',
                'allowance' => 'nullable|string|max:80',
                'trip_type_id' => 'nullable',
                'hotel_condition_id' => 'nullable',
                'start_time' => 'nullable|string|max:32',
                'end_time' => 'nullable|string|max:32',
            ]);
        } else {
            $rules = array_merge($base, [
                'date' => 'required|date',
                'purpose' => 'required|string|max:500',
                'reimbursement_department_id' => 'required|integer',
                'currency' => 'required|array|min:1',
                'cost_type_id' => 'required|array',
                // Readonly / dihitung JS — boleh kosong sesaat, dicek di baris detail
                'nominal_pengajuan' => 'nullable|string|max:80',
                'allowance' => 'nullable|string|max:80',
                'trip_type_id' => 'nullable',
                'hotel_condition_id' => 'nullable',
                'start_time' => 'nullable|string|max:32',
                'end_time' => 'nullable|string|max:32',
            ]);
        }

        $messages = [
            'date.required' => 'Tanggal transaksi wajib diisi.',
            'purpose.required' => 'Purpose wajib diisi.',
            'reimbursement_department_id.required' => 'Department wajib dipilih.',
            'currency.required' => 'Rincian biaya (kolom currency) wajib ada.',
            'currency.min' => 'Minimal satu baris rincian biaya.',
            'cost_type_id.required' => 'Rincian biaya wajib diisi.',
        ];

        $validator = Validator::make($request->all(), $rules, $messages);

        if (!$allowIncomplete) {
            $validator->after(function ($v) use ($request) {
                $costTypes = (array) $request->input('cost_type_id', []);
                $hasDetail = false;
                foreach ($costTypes as $idx => $ct) {
                    if (trim((string) $ct) === '') {
                        continue;
                    }
                    $hasDetail = true;
                    $labels = [
                        'destination' => 'Remarks / tujuan biaya',
                        'currency' => 'Mata uang',
                        'payment_type' => 'Tipe pembayaran',
                        'idr_rate' => 'IDR rate',
                        'amount' => 'Jumlah',
                    ];
                    foreach ($labels as $field => $label) {
                        $arr = (array) $request->input($field, []);
                        if (!array_key_exists($idx, $arr) || trim((string) $arr[$idx]) === '') {
                            $v->errors()->add(
                                $field . '.' . $idx,
                                $label . ' pada baris ' . ($idx + 1) . ' wajib diisi.'
                            );
                        }
                    }
                }
                if (!$hasDetail) {
                    $v->errors()->add('cost_type_id', 'At least one expense detail row (select a cost type) must be filled in completely.');
                }
            });
        }

        $validator->validate();
    }

    /**
     * Validasi form travel utama (create/store). Final submit ("save") wajib
     * mengisi setiap baris rincian biaya secara lengkap — termasuk Payment
     * Type — sebelum data disimpan. Draft ("save_draft"/"save_item") boleh
     * belum lengkap.
     */
    private function validateTravelSubmissionRequest(Request $request, bool $isFinalSubmit, ?int $excludeReimbursementId = null): void
    {
        if (!$isFinalSubmit) {
            return;
        }

        $errors = \App\Support\TravelSubmissionValidator::findErrors((array) $request->input('reimburse', []));

        if (!empty($errors)) {
            throw ValidationException::withMessages(['reimburse' => $errors]);
        }

        $this->guardAgainstDuplicateTripDates($request, $excludeReimbursementId);
    }

    /**
     * Rejects a request PHP cut short at max_input_vars. Everything past the
     * limit is dropped without any error -- the SUBMIT / DRAFT button (last in
     * the form) first -- so the save would otherwise be misread as "no action"
     * or, worse, validated and stored with the last days missing. Must run
     * before anything that reads the action buttons or the reimburse[] rows.
     */
    private function guardAgainstTruncatedFormFields(): void
    {
        $limit = (int) ini_get('max_input_vars');

        if (TruncatedFormInput::wasTruncated($_POST, $limit)) {
            throw ValidationException::withMessages([
                'form' => [TruncatedFormInput::message($limit)],
            ]);
        }
    }

    /**
     * Rejects a request whose uploaded files did not all arrive. PHP drops every
     * file part past max_file_uploads (default 20) without any error, so a
     * submission with more files than that used to save quietly with the last
     * ones missing (Oct 2026: 26 files in, 20 stored). The form posts exactly one
     * reimburse[i][file_types][] entry per new file, so more entries than files
     * received means files were lost in transit. Runs before anything is written,
     * for drafts as well as final submits -- a draft is where the loss happened.
     */
    private function guardAgainstTruncatedUploads(Request $request): void
    {
        $expected = 0;
        $received = 0;
        foreach ((array) $request->input('reimburse', []) as $key => $value) {
            // A file PHP rejected (e.g. over upload_max_filesize) still counts
            // as "received" below; fail loudly before anything is written.
            foreach ((array) $request->file('reimburse.' . $key . '.files', []) as $upload) {
                $this->failOnRejectedUpload($upload);
            }
            $expected += count((array) data_get($value, 'file_types', []));
            $received += count(array_filter(
                (array) $request->file('reimburse.' . $key . '.files', []),
                function ($file) {
                    return $file instanceof UploadedFile;
                }
            ));
        }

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

    /**
     * Hard block when this applicant already has a (non-rejected) travel
     * submission covering one of these trip days. Agreed with the approvers
     * (Sep 2026): a day may only be claimed once, so a left-out day has to be
     * filed inside a later business trip with the reason in its remarks --
     * hence no "continue anyway" path, here or in the form.
     *
     * Scoped to the applicant, unlike the invoice/OCR checks: two different
     * people travelling on the same date is perfectly normal.
     */
    private function guardAgainstDuplicateTripDates(Request $request, ?int $excludeReimbursementId = null): void
    {
        $dates = [];
        foreach ((array) $request->input('reimburse', []) as $leg) {
            $date = is_array($leg) ? trim((string) ($leg['date'] ?? '')) : '';
            if ($date !== '') {
                $dates[] = substr($date, 0, 10);
            }
        }

        if (empty($dates)) {
            return;
        }

        // The submission being edited must not collide with its own saved
        // days -- its id comes from the route, not the form body.
        $taken = \App\Support\ReimbursementDuplicateGuard::findDuplicateTravelTripDates(
            (int) auth()->id(),
            $dates,
            $excludeReimbursementId
        );

        if (empty($taken)) {
            return;
        }

        throw ValidationException::withMessages([
            'reimburse' => [
                'Anda sudah pernah mengajukan reimbursement travel untuk tanggal '
                . implode(', ', $taken)
                . '. Silakan perbaiki tanggalnya, atau ajukan hari yang terlewat lewat business trip berikutnya dan jelaskan alasannya di kolom Remarks.',
            ],
        ]);
    }

    /**
     * Hard block on saving a cost-line row whose OCR-extracted No.
     * Invoice/Receipt number is already used elsewhere -- the row-level
     * analog of the old day-level guardAgainstDuplicateItemInvoice(). Skips
     * silently when OCR couldn't read a number (blank never blocks -- see
     * ReceiptOcrVerifier) or when re-saving a row leaves its own
     * already-stored number unchanged.
     *
     * Checked by (invoice, transaction date, amount) rather than invoice
     * number alone -- one Bill No/invoice can legitimately span several days
     * (e.g. a hotel Guest Folio with the same Bill No on 3, 4 and 5 Aug), so
     * a plain number match would wrongly reject the 2nd/3rd day's valid row.
     * See ReimbursementDuplicateGuard::invoiceLineAlreadyUsed().
     *
     * @param mixed $amountRaw
     */
    private function guardAgainstDuplicateRowInvoice(?int $excludeDetailId, string $normalizedInvoice, string $legDate, $amountRaw, string $excludeTable = 'reimbursement_travel_details'): void
    {
        if ($normalizedInvoice === '') {
            return;
        }

        if ($excludeDetailId) {
            $current = \App\Support\DuplicateInvoiceChecker::normalizeNumber(
                (string) (DB::table($excludeTable)->where('id', $excludeDetailId)->value('no_invoice') ?? '')
            );
            if ($normalizedInvoice === $current) {
                return;
            }
        }

        $invoiceError = \App\Support\ReimbursementDuplicateGuard::rejectionMessageForInvoiceLine(
            $normalizedInvoice,
            $legDate,
            $this->normalizeTravelAmountValue($amountRaw ?? '')
        );
        if ($invoiceError) {
            throw ValidationException::withMessages(['evidence' => [$invoiceError]]);
        }
    }

    /** SHA-256 of an uploaded file's bytes, read before it's move()'d away. Null if unreadable. */
    private function hashUploadedFile(UploadedFile $file): ?string
    {
        try {
            $path = $file->getRealPath();
            if (!$path || !is_file($path)) {
                return null;
            }
            $hash = hash_file('sha256', $path);
            return $hash !== false ? $hash : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The same physical receipt photo (identical byte content) being
     * uploaded as evidence on another (non-rejected) travel submission --
     * this alone is always suspicious regardless of tanggal/No Invoice/
     * Nominal, so it stays a separate, independent check. It used to run
     * alongside a date+currency+amount+destination+cost-type combo block
     * that ignored the invoice number entirely; that combo block is
     * removed -- a duplicate is now only flagged when tanggal + No Invoice
     * + Nominal ALL match (business decision, Sep 2026), which
     * guardAgainstDuplicateRowInvoice() enforces per row.
     *
     * @param UploadedFile[] $newlyUploadedFiles
     */
    private function guardAgainstDuplicateEvidenceFile(array $newlyUploadedFiles): void
    {
        foreach ($newlyUploadedFiles as $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }
            $hash = $this->hashUploadedFile($file);
            if (!$hash) {
                continue;
            }
            $duplicateEvidence = DB::table('reimbursement_attachments')
                ->join('reimbursement', 'reimbursement.id', '=', 'reimbursement_attachments.reimbursement_id')
                ->where('reimbursement_attachments.module', 'travel')
                ->where('reimbursement_attachments.file_hash', $hash)
                ->where('reimbursement.status', '!=', 4)
                ->exists();
            if ($duplicateEvidence) {
                throw ValidationException::withMessages([
                    'evidence' => ['This proof/receipt photo has already been uploaded in another travel reimbursement submission. Please upload a different proof.'],
                ]);
            }
        }
    }

    /**
     * Hard block when the OCR reading of an uploaded receipt/invoice photo
     * doesn't match the typed No. Invoice/Receipt or amount for this cost
     * line. Results are cached per-file (keyed by spl_object_id) so
     * buildAttachmentPayload() can persist them onto the
     * ReimbursementAttachment row without re-running OCR. A broken/
     * unconfigured OCR service never blocks -- only a real detected
     * mismatch does (see ReceiptOcrVerifier).
     *
     * @param UploadedFile[] $files
     */
    /**
     * OCRs each newly uploaded receipt to read its No. Invoice/Receipt --
     * amount is not verified against the receipt, it's manual input only.
     * Results are cached per-file (keyed by spl_object_id) so
     * buildAttachmentPayload() can persist them onto the
     * ReimbursementAttachment row without re-running OCR.
     *
     * @param UploadedFile[] $files
     * @return string first non-empty OCR-extracted No. Invoice/Receipt
     *   among the given files (normalized), or '' if OCR read none.
     */
    private function extractReceiptInvoiceNumber(array $files): string
    {
        $extractedInvoice = '';
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }
            $result = $this->ocrResultFor($file);
            if ($extractedInvoice === '' && !empty($result['extracted_no_invoice'])) {
                $extractedInvoice = \App\Support\DuplicateInvoiceChecker::normalizeNumber($result['extracted_no_invoice']);
            }
        }

        return $extractedInvoice;
    }

    /** OCRs $file, caching by object identity in $ocrResultsByFileId so the same UploadedFile is never sent to the OCR provider twice within one request (e.g. once during guardAgainstDuplicateInvoiceWithinSubmission()'s pre-check, once again here). */
    private function ocrResultFor(UploadedFile $file): array
    {
        $key = spl_object_id($file);
        if (!isset($this->ocrResultsByFileId[$key])) {
            $this->ocrResultsByFileId[$key] = (new \App\Support\ReceiptOcrVerifier())->read($file);
        }

        return $this->ocrResultsByFileId[$key];
    }

    /**
     * Hard block when two DIFFERENT files uploaded in the SAME submission
     * (any day, whether attached at day level or tagged to a specific
     * Expense Detail row) read the same No. Invoice/Receipt number -- e.g.
     * uploading one photo of a receipt as a PNG and again as a PDF. Every
     * other duplicate check in this controller (guardAgainstDuplicateRowInvoice,
     * guardAgainstDuplicateEvidenceFile's file-hash check, the day-level
     * resolveTravelRowInvoiceNumber()) only compares against rows/files
     * already SAVED in the database, so two never-yet-saved files submitted
     * together in one store() call slip past all of them: neither one has a
     * database row for the other to collide with yet. Runs once, up front,
     * before anything is written -- a hard ValidationException here rolls
     * back the whole submission cleanly (nothing has been created yet).
     *
     * @param UploadedFile[] $allFiles every file across every day in this submission, in submission order
     */
    private function guardAgainstDuplicateInvoiceWithinSubmission(array $allFiles): void
    {
        if (!\App\AppSetting::isTravelOcrCheckEnabled()) {
            return;
        }

        /** @var array<string, string> $seenBy normalized invoice number => the first file's original name that read it */
        $seenBy = [];
        foreach ($allFiles as $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }
            $result = $this->ocrResultFor($file);
            $rawInvoice = $result['extracted_no_invoice'] ?? null;
            if (empty($rawInvoice)) {
                continue;
            }
            $normalized = \App\Support\DuplicateInvoiceChecker::normalizeNumber($rawInvoice);
            if ($normalized === '') {
                continue;
            }

            $originalName = 'file';
            try {
                $originalName = (string) $file->getClientOriginalName();
            } catch (\Throwable $e) {
                // keep the generic fallback name
            }

            if (isset($seenBy[$normalized]) && $seenBy[$normalized] !== $originalName) {
                throw ValidationException::withMessages([
                    'evidence' => ["No. Invoice/Receipt \"{$rawInvoice}\" was read in more than one file uploaded in this submission ({$seenBy[$normalized]} and {$originalName}). Each invoice may only be uploaded once -- remove one of the duplicate files."],
                ]);
            }

            $seenBy[$normalized] = $originalName;
        }
    }

    /**
     * Every file across every day of this submission, in submission order --
     * day-level (untagged) files and row-tagged files alike, plus the legacy
     * single file/proof fields -- for guardAgainstDuplicateInvoiceWithinSubmission().
     * Mirrors exactly which files store()'s own per-day loop treats as this
     * day's evidence (see $ocrCandidateFiles there), just gathered across
     * every day up front instead of one day at a time.
     */
    private function collectAllSubmissionFiles(Request $request): array
    {
        $all = [];
        foreach ((array) $request->input('reimburse', []) as $key => $value) {
            $multiFiles = (array) $request->file('reimburse.'.$key.'.files', []);
            foreach ($multiFiles as $file) {
                if ($file instanceof UploadedFile) {
                    $all[] = $file;
                }
            }

            $legacyProof = $request->file('reimburse.'.$key.'.proof');
            if ($legacyProof instanceof UploadedFile) {
                $all[] = $legacyProof;
            }
            $legacyMain = $request->file('reimburse.'.$key.'.file');
            if ($legacyMain instanceof UploadedFile) {
                $all[] = $legacyMain;
            }
        }

        return $all;
    }

    /**
     * Falls back to the previous save's stored invoice number when this save
     * carries no fresh OCR read -- e.g. the row's attachment was kept as-is
     * (not re-uploaded) rather than re-uploaded, which never runs OCR at
     * all. Without this, resaving a row without touching its receipt would
     * silently wipe out a No. Invoice/Receipt that was already OCR-verified,
     * making the duplicate check on it moot on every subsequent edit.
     */
    private function carryForwardInvoiceNumber(string $extractedInvoice, ?int $oldDetailId, string $table = 'reimbursement_travel_details'): string
    {
        if ($extractedInvoice !== '' || !$oldDetailId) {
            return $extractedInvoice;
        }

        $stored = \App\Support\DuplicateInvoiceChecker::normalizeNumber(
            (string) (DB::table($table)->where('id', $oldDetailId)->value('no_invoice') ?? '')
        );
        if ($stored !== '') {
            return $stored;
        }

        // Blank in storage too -- this row's evidence may simply have never
        // been OCR'd yet (e.g. attached before this feature existed). Give
        // its still-unchecked attachment(s) one chance to catch up now,
        // instead of staying silently unverified forever.
        return (new \App\Support\ReceiptOcrVerifier())->backfillUncheckedAttachment($table, $oldDetailId);
    }

    /**
     * Resolves a co-traveler's typed No. Invoice/Receipt into a link to the
     * OTHER traveler's already-uploaded evidence, instead of asking this row
     * to upload the same physical receipt again -- e.g. two travelers
     * sharing one hotel room where only one of them has the Guest Folio.
     * Only reached when the row carries no upload of its own (see
     * resolveTravelRowInvoiceNumber()). Rejects a number that can't be found,
     * and rejects self-reference (that's just re-claiming your own other
     * expense twice, not a co-traveler story).
     *
     * @return array{no_invoice:string,reference_reimbursement_id:?int}
     */
    private function resolveReferencedRowInvoice(string $referenceInvoiceRaw, int $ownerUserId, ?int $excludeReimbursementId, string $legDate = ''): array
    {
        $number = \App\Support\DuplicateInvoiceChecker::normalizeNumber($referenceInvoiceRaw);

        $owner = \App\Support\ReimbursementDuplicateGuard::findClaimOwnerByInvoiceNumber($number, $excludeReimbursementId);
        if (!$owner) {
            throw ValidationException::withMessages([
                'evidence' => ["No. Invoice/Receipt \"{$number}\" that you referenced was not found in any other reimbursement submission. Make sure the number is correct, or upload your own proof."],
            ]);
        }

        if ($owner['user_id'] === $ownerUserId) {
            throw ValidationException::withMessages([
                'evidence' => ["No. Invoice/Receipt \"{$number}\" is your own claim in another submission -- references are only for proof that belongs to a different co-traveler. Upload your own proof, or enter your co-traveler's Invoice No."],
            ]);
        }

        // Same-trip rules, enforced server-side too: owner's expense approved and
        // this day's date inside the owner's trip dates.
        $block = \App\Support\ReimbursementDuplicateGuard::sameTripBlockReason($owner, $legDate, $legDate);
        if ($block !== null) {
            $reason = $block === 'not_approved'
                ? 'the claim of that invoice owner has not been approved yet'
                : 'your trip dates do not overlap with the invoice owner trip';
            throw ValidationException::withMessages([
                'evidence' => ["No. Invoice/Receipt \"{$number}\" cannot be referenced: {$reason}. Upload your own proof."],
            ]);
        }

        return [
            'no_invoice' => $number,
            'reference_reimbursement_id' => $owner['reimbursement_id'],
        ];
    }

    /**
     * Single gate for every row-level No. Invoice/Receipt resolution --
     * behind App\AppSetting::isTravelOcrCheckEnabled(). Off
     * means no Gemini call happens at all (no extraction, no backfill, no
     * duplicate check); the row simply saves with no invoice number, same
     * as before this feature existed. On means the existing OCR + carry-
     * forward + duplicate-guard pipeline runs exactly as it always has.
     *
     * A row with NO uploaded file but a typed $referenceInvoiceRaw links to
     * another traveler's claim instead (see resolveReferencedRowInvoice()) --
     * a row with both an upload and a reference just uses its own upload,
     * the reference is silently ignored.
     *
     * @param UploadedFile[] $files
     * @param mixed $amountRaw
     * @param string $idTable which table $oldDetailId belongs to -- the legacy
     *   per-row callers (add-item flow) pass a reimbursement_travel_details id,
     *   the day-level callers (store()/updateInquiry(), Sep 2026 redesign) pass
     *   a reimbursement_travel (day) id and 'reimbursement_travel' here.
     * @return array{no_invoice:string,reference_reimbursement_id:?int}
     */
    private function resolveTravelRowInvoiceNumber(
        array $files,
        ?int $oldDetailId,
        string $legDate,
        $amountRaw,
        string $referenceInvoiceRaw = '',
        int $ownerUserId = 0,
        ?int $excludeReimbursementId = null,
        string $idTable = 'reimbursement_travel_details',
        string $submittedInvoiceNumber = ''
    ): array {
        if (!\App\AppSetting::isTravelOcrCheckEnabled()) {
            return ['no_invoice' => '', 'reference_reimbursement_id' => null];
        }

        $referenceInvoiceRaw = trim((string) $referenceInvoiceRaw);
        if (empty($files) && $referenceInvoiceRaw !== '') {
            return $this->resolveReferencedRowInvoice($referenceInvoiceRaw, $ownerUserId, $excludeReimbursementId, $legDate);
        }

        // Day-level uploads already carry the freshly OCR'd No. Invoice from
        // the pre-submit verify call (shown/editable in the OCR summary). Prefer
        // it when non-empty so a manual correction is honoured and save-time
        // re-OCRs the file only as a fallback.
        $freshest = trim((string) $submittedInvoiceNumber);
        if ($freshest === '') {
            $freshest = $this->carryForwardInvoiceNumber(
                $this->extractReceiptInvoiceNumber($files),
                $oldDetailId,
                $idTable
            );
        } else {
            $freshest = \App\Support\DuplicateInvoiceChecker::normalizeNumber($freshest);
            if ($freshest === '') {
                $freshest = $this->carryForwardInvoiceNumber('', $oldDetailId, $idTable);
            }
        }
        $this->guardAgainstDuplicateRowInvoice($oldDetailId, $freshest, $legDate, $amountRaw, $idTable);

        return ['no_invoice' => $freshest, 'reference_reimbursement_id' => null];
    }

    /**
     * A row linked via reference_reimbursement_id (same-trip legitimate
     * duplicate: co-traveler is only claiming allowance, not re-billing an
     * expense someone else already claimed) must never carry its own
     * expense cost -- otherwise the same hotel invoice would be paid out
     * twice. Allowance itself lives on reimbursement_travel, not this
     * detail row, so it is unaffected.
     */
    private function zeroExpenseForReferencedRow(ReimbursementTravelDetail $detail, array $rowInvoice): void
    {
        if ($rowInvoice['reference_reimbursement_id'] === null) {
            return;
        }

        $detail->amount = 0;
        $detail->idr_rate = 0;
        $detail->tax = 0;
    }

    /**
     * Whether this save request wants a JSON response instead of a full-page
     * redirect -- the tab-based add/edit-item forms submit via AJAX (see
     * public/js/reimbursement-travel-tabs.js) so the pane can be refreshed in
     * place instead of the browser reloading the whole page.
     */
    private function wantsAjaxSave(Request $request): bool
    {
        return $request->ajax() || $request->wantsJson();
    }

    /**
     * Converts a successful save's RedirectResponse into a JSON response
     * carrying the same target URL + flashed message, when the request wants
     * one -- the client decides what to do with that URL (swap the pane in
     * place for an add-item URL, or navigate away for anything else, e.g.
     * the approval list). Non-AJAX requests get the exact same redirect as
     * always, unchanged.
     */
    private function respondAfterTravelSave(Request $request, \Illuminate\Http\RedirectResponse $return)
    {
        if (!$this->wantsAjaxSave($request)) {
            return $return;
        }

        return response()->json([
            'success' => true,
            'redirect_url' => $return->getTargetUrl(),
            'message' => session('success'),
        ]);
    }

    /**
     * Same idea as respondAfterTravelSave() but for a caught non-validation
     * error -- keeps the exact existing redirect-with-error behavior for
     * normal requests, and returns a clean 422 JSON error for AJAX ones
     * instead of a redirect the client would never navigate to.
     */
    private function respondErrorForTravelSave(Request $request, string $message, \Illuminate\Http\RedirectResponse $fallback)
    {
        if (!$this->wantsAjaxSave($request)) {
            return $fallback;
        }

        return response()->json([
            'success' => false,
            'errors' => ['error' => [$message]],
        ], 422);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        
        $id_user = auth()->user()->id;
        
        
        if(request()->ajax())
        {
            if(in_array(auth()->user()->jabatan, ['superadmin', 'admin'], true)) {
                $data = Reimbursement::leftJoin('master_project','reimbursement.id_project','master_project.id')
                        ->select('reimbursement.*','master_project.nama','master_project.no_project','master_project.keterangan')
                        ->where('reimbursement.reimbursement_type',2);
            } else {
                $status = $request->status;
                if($status==null) {
                    $data = Reimbursement::leftJoin('master_project','reimbursement.id_project','master_project.id')
                        ->leftJoin('users','users.id','reimbursement.id_user')
                        ->select('reimbursement.*','master_project.nama','master_project.no_project','master_project.keterangan')
                        ->where('reimbursement.reimbursement_type',2)->where('reimbursement.id_user', $id_user);    
                } else {
                    $data = Reimbursement::leftJoin('master_project','reimbursement.id_project','master_project.id')
                        ->leftJoin('users','users.id','reimbursement.id_user')
                        ->select('reimbursement.*','master_project.nama','master_project.no_project','master_project.keterangan')
                        ->where('reimbursement.reimbursement_type',2)->where('reimbursement.status',$request->status)->where('reimbursement.id_user', $id_user);    
                }
                
            }

            if(isset($request->first) && $request->first != "") {
                $data = $data->whereDate('reimbursement.date','>=',$request->first);
            }

            if(isset($request->last) && $request->last != "") {
                $data = $data->whereDate('reimbursement.date','<=',$request->last);
            }
            
             if(isset($request->status) && $request->status != "" && $request->status != "ALL") {
                $data = $data->where('reimbursement.status',$request->status);
            }

            if(isset($request->driver) && $request->driver != "") {
                $data = $data->where('reimbursement.id_user','=',$request->driver);
            }
            
            if(auth()->user()->jabatan == 'karyawan') {
                $data = $data->where('reimbursement.id_user', auth()->user()->id);
            }

            $data = ReimbursementInquiryNoFilter::apply($data, $request);

            $data = $data->orderBy('reimbursement.id', 'DESC');
            
            return datatables()->of($data)  
            ->addColumn('status_label', function ($data) {
                if($data->status == 0 ){
                $button = '<button" class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                }elseif ($data->status == 1) {
                $button = '<button  class="view btn btn-success btn-sm">APPROVED HEAD DEPT</button>';
                } elseif ($data->status == 2) {
                $button = '<button   class="view btn btn-success btn-sm">APPROVED HR GA</button>';
                } elseif ($data->status == 11) {
                $button = '<button class="view btn btn-success btn-sm">APPROVED FINANCE SUPERVISOR</button>';
                } elseif ($data->status == 3) {
                $button = '<button  class=" view btn btn-success btn-sm">APPROVED FINANCE MANAGER / PROCESS SETTLEMENT</button>';
                } 
                elseif ($data->status == 4){
                    $button = '<button  class="view btn btn-danger btn-sm">REJECTED</button>';
                }
                elseif ($data->status == 5){
                    $button = '<button  class="view btn btn-success btn-sm">SETTLED</button>';
                }
                elseif ($data->status == 9){
                    if($data->mengetahui_op=='-') {
                        $meng = 'HEAD DEPT';
                    } else if($data->mengetahui_finance=='-') {
                        $meng = 'HR GA';
                    } else if($data->mengetahui_owner=='-') {
                        $meng = 'FINANCE';
                    } 
                    $button = '<button  class="view btn btn-danger btn-sm">REJECTED</button>';
                } elseif ($data->status == 10){
                    $button = '<button  class="view btn btn-warning btn-sm">DRAFT</button>';
                } else {
                  $button = '';
                }

                return $button;

            })
            ->addColumn('action', function ($data) {
                $buttons = '<div style="display:flex; gap:4px; align-items:center;">';

                // Show button (always visible)
                $buttons .= '<a href="' . route('reimbursement-travel.show', $data->id) . '" class="btn btn-info btn-sm" title="Detail" aria-label="Detail"><i class="fa fa-eye"></i></a>';

                // Edit button (only when the user may still edit it, e.g. not while Pending)
                if ($this->travelEditAuthorized($data)) {
                    $buttons .= '<a href="' . route('reimbursement-travel.edit', $data->id) . '" class="btn btn-primary btn-sm" title="Edit" aria-label="Edit"><i class="fa fa-edit"></i></a>';
                }

                // Delete button (only for status 0 or 10)
                if (in_array((int) $data->status, [0, 10], true)) {
                    $buttons .= '<form method="POST" action="' . route('reimbursement-travel.destroy', $data->id) . '" style="display:inline-block; margin:0;" onsubmit="return confirm(\'Yakin ingin menghapus pengajuan ini?\')">'
                        . csrf_field()
                        . method_field('DELETE')
                        . '<button type="submit" class="btn btn-danger btn-sm" title="Delete" aria-label="Delete"><i class="fa fa-trash"></i></button></form>';
                } else {
                    $buttons .= '<span>-</span>';
                }

                $buttons .= '</div>';
              
                return $buttons;

            })
            ->addColumn('checkbox', function ($data) {
                    
                    $cek = '<div class="form-check"><input class="form-check-input check-print" type="checkbox" value="'.$data->id.'"></div>';
                    return $cek;
            })
            ->editColumn('no_project', function ($data) {
               
                return optional($data->user)->name ?? $data->created_by ?? '-';
            })
            ->addColumn('nominal_pengajuan', function ($data) {
                $button ='';
                $button .= number_format($data->nominal_pengajuan,0, ',' , '.');
                return $button;
            })
            ->editColumn('no_reimbursement', function ($data) {
                return $data->no_reimbursement;
            })
            ->rawColumns(['status_label', 'action', 'checkbox', 'nominal_pengajuan'])
            ->make(true);
        }
        
        $check_approval  = DB::select( DB::raw("SELECT count(id) AS id FROM users WHERE id_approval = '$id_user'"))['0']->id;

        return view('reimbursement-travel.index',[
            'check_approval' => $check_approval,
            'project' => Master_project::get(),
            'kelompok' => Master_kelompok_kegiatan::get(),
            'daftar' => Master_daftar_rencana::get(),
            'driver' => User::whereIn('id',Reimbursement::select('id_user')->get()->pluck('id_user'))->get()
        ]);
    }
    
    
    public function approval(Request $request)
    {
        if(request()->ajax())
        {
            $id_user = auth()->user()->id;           
            
            if(in_array(auth()->user()->jabatan, ['Finance', 'HR', 'HR GA', 'Finance Supervisor', 'Finance Manager', 'Owner', 'superadmin', 'admin'], true)) {
                $data = Reimbursement::leftJoin('master_project','reimbursement.id_project','master_project.id')
                        ->select('reimbursement.*','master_project.nama','master_project.no_project','master_project.keterangan')
                        ->where('reimbursement.reimbursement_type',2)->where('reimbursement.status', '!=',10);
            } else {
                $status = $request->status;
                if($status==null) {
                    $data = Reimbursement::leftJoin('master_project','reimbursement.id_project','master_project.id')
                        ->leftJoin('users','users.id','reimbursement.id_user')
                        ->select('reimbursement.*','master_project.nama','master_project.no_project','master_project.keterangan')
                        ->where('reimbursement.reimbursement_type',2)->where('reimbursement.status', '!=',10)->where('users.id_approval', $id_user);    
                } else {
                    $data = Reimbursement::leftJoin('master_project','reimbursement.id_project','master_project.id')
                        ->leftJoin('users','users.id','reimbursement.id_user')
                        ->select('reimbursement.*','master_project.nama','master_project.no_project','master_project.keterangan')
                        ->where('reimbursement.reimbursement_type',2)->where('reimbursement.status', '!=',10)->where('reimbursement.status',$request->status)->where('users.id_approval', $id_user);    
                }
                
            }
            
            if(isset($request->first) && $request->first != "") {
                $data = $data->whereDate('reimbursement.date','>=',$request->first);
            }

            if(isset($request->last) && $request->last != "") {
                $data = $data->whereDate('reimbursement.date','<=',$request->last);
            }
            
             if(isset($request->status) && $request->status != "" && $request->status != "ALL") {
                $data = $data->where('reimbursement.status',$request->status);
            }

            if(isset($request->user_id) && $request->user_id != "") {
                $data = $data->where('reimbursement.id_user','=',$request->user_id);
            }
            
            if(auth()->user()->jabatan == 'karyawan') {
                $data = $data->where('reimbursement.id_user', auth()->user()->id);
            }

            $data = ReimbursementInquiryNoFilter::apply($data, $request);

            

            $data = $data->orderBy('reimbursement.no_reimbursement', 'DESC');
            return datatables()->of($data)
            ->addColumn('action', function ($data) {
                if($data->status == 0 ){
                $button = '<button" class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                } elseif ($data->status == 1) {
                $button = '<button  class="view btn btn-success btn-sm">APPROVED HEAD DEPT</button>';
                } elseif ($data->status == 2) {
                $button = '<button   class="view btn btn-success btn-sm">APPROVED HR GA</button>';
                } elseif ($data->status == 11) {
                $button = '<button class="view btn btn-success btn-sm">APPROVED FINANCE SUPERVISOR</button>';
                } elseif ($data->status == 3) {
                $button = '<button  class=" view btn btn-success btn-sm">APPROVED FINANCE MANAGER / PROCESS SETTLEMENT</button>';
                } elseif ($data->status == 4){
                    $button = '<button  class="view btn btn-danger btn-sm">REJECTED</button>';
                } elseif ($data->status == 5){
                    $button = '<button  class="view btn btn-success btn-sm">SETTLED</button>';
                } elseif ($data->status == 9){
                    if($data->mengetahui_op=='-') {
                        $meng = 'HEAD DEPT';
                    } else if($data->mengetahui_finance=='-') {
                        $meng = 'HR GA';
                    } else if($data->mengetahui_owner=='-') {
                        $meng = 'FINANCE';
                    } else {
                        $meng = '';
                    }
                    $button = '<button  class="view btn btn-danger btn-sm">REJECTED '.$meng.'</button>';
                } else {
                  $button = '';
                }
                $button .= '&nbsp;&nbsp;';

                return $button;

            })
            ->addColumn('checkbox', function ($data) {
                    
                    $cek = '<div class="form-check"><input class="form-check-input check-print" type="checkbox" value="'.$data->id.'"></div>';
                    return $cek;
            })
            ->editColumn('no_project', function ($data) {
               
                return optional($data->user)->name ?? $data->created_by ?? '-';
            })
            ->addColumn('nominal_pengajuan', function ($data) {
                $button ='';
                $button .= number_format($data->nominal_pengajuan,0, ',' , '.');
                return $button;
            })
            ->editColumn('no_reimbursement', function ($data) {
                return "<a href='".route('reimbursement-travel.show',$data->id)."'>".$data->no_reimbursement."</a>";
            })
            ->rawColumns(['action', 'checkbox','nominal_pengajuan','no_reimbursement'])
            ->make(true);
        }

        return view('reimbursement-travel.approval',[
            'project' => Master_project::get(),
            'kelompok' => Master_kelompok_kegiatan::get(),
            'daftar' => Master_daftar_rencana::get(),
            'driver' => User::whereIn('id',Reimbursement::select('id_user')->get()->pluck('id_user'))->get()
        ]);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        
        $tripTypes = TravelTripType::where('type','LOCAL')->get();
        $types = TravelType::get();
        $hotelCondition = TravelHotelCondition::get();

        return view('reimbursement-travel.create',[
            "trip_types" => $tripTypes,
            "types" => $types,
            "hotel_conditions" => $hotelCondition,
            "not_stay_hotel_condition_id" => $this->resolveNotStayHotelConditionId(),
            "travelEntertainmentOcrEnabled" => \App\AppSetting::isTravelOcrCheckEnabled(),
        ]);

    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function createOverseas()
    {
        
        $tripTypes = TravelTripType::where('type','INTERNATIONAL')->where('is_show', 1)->get();
        $types = TravelType::get();
        $hotelCondition = TravelHotelCondition::get();

        return view('reimbursement-travel.create-overseas',[
            "trip_types" => $tripTypes,
            "types" => $types,
            "hotel_conditions" => $hotelCondition,
            "not_stay_hotel_condition_id" => $this->resolveNotStayHotelConditionId(),
            "travelEntertainmentOcrEnabled" => \App\AppSetting::isTravelOcrCheckEnabled(),
        ]);

    }

    
    public function store(Request $request)
    {
        $this->guardAgainstTruncatedFormFields();
        $this->validateTravelSubmissionRequest($request, isset($_POST['save']) && !isset($_POST['save_draft']));
        // No standalone date-only block here -- a duplicate is only flagged
        // when tanggal + No Invoice + Nominal ALL match an existing claim
        // (business decision, Sep 2026), which is enforced per row by
        // guardAgainstDuplicateRowInvoice() below.

        // Catches the same invoice uploaded twice (e.g. once as a PNG, once
        // as a PDF) WITHIN this one submission, across every day -- every
        // other duplicate check here only compares against rows/files
        // already saved in the database, which a brand-new submission has
        // none of yet. Runs before the transaction starts (nothing to roll
        // back) and before any files are moved to permanent storage.
        $this->guardAgainstTruncatedUploads($request);
        $this->guardAgainstDuplicateInvoiceWithinSubmission($this->collectAllSubmissionFiles($request));

        if (isset($_POST['save'])) {
            $status = 0;
            $notif = 'Reimbursement Successfully Submitted';
        } else if (isset($_POST['save_draft'])) {
            $status = 10; // DRAFT
            $notif = 'Reimbursement Successfully Saved as Draft';
        } else if (isset($_POST['save_item'])) {
            $status = 10;
            $notif = 'redirect';
        } else {
            // A redirect would be followed by the AJAX save and misread as a
            // broken JSON reply, so AJAX gets a plain 422 message instead.
            return $this->respondErrorForTravelSave($request, 'Unrecognized action. Use the SUBMIT or DRAFT button.', redirect()->back()->withInput()->withErrors(['Unrecognized action. Use the SUBMIT or DRAFT button.']));
        }

        DB::beginTransaction();
        try {
            $total = 0;
            foreach ($request->reimburse as $key => $value) {
                $total += (int) round($this->normalizeTravelMoneyValue($value['total'] ?? ''));
            }            

            $data = [
                "id_user" => auth()->user()->id,
                "no_reimbursement" => "PENDING",
                "date" => $request->reimburse['0']['date'],
                "mengetahui_op" => "-",
                "mengetahui_finance" => "-",
                "mengetahui_owner" => "-",
                "nominal_pengajuan" => $total,
                "status" => $status,
                "reimbursement_type" => 2,
                "created_by" => auth()->user()->name,
                "remark" => $request->remark,
                // Department yang dipilih di form. Tanpa baris ini nilai yang
                // dikirim user dibuang dan kolomnya tersimpan NULL, sehingga
                // pengajuan selalu tampil sebagai departemen pertama di daftar
                // walau user sudah menggantinya sebelum submit. Semua jalur
                // update lain (saveItem/updateItem/updateAllItems) sudah
                // menyimpannya; store() satu-satunya yang terlewat.
                "reimbursement_department_id" => $request->reimbursement_department_id,
                "travel_type" => $request->travel_type,
                "idr_rate" => $this->normalizeTravelMoneyValue($request->idr_rate ?? ''),
                "usd_rate" => $this->normalizeTravelMoneyValue($request->usd_rate ?? ''),
                "jpy_rate" => $this->normalizeTravelMoneyValue($request->jpy_rate ?? ''),
            ];
    
            $data = Reimbursement::create($data);
            $ticketNumber = Reimbursement::buildTicketNumber('T', $data->id);
            $data->update(['no_reimbursement' => $ticketNumber]);
            $data->no_reimbursement = $ticketNumber;
            ActivityLogger::log(
                'reimbursement-travel',
                $status == 10 ? 'draft' : 'create',
                $status == 10 ? 'Reimbursement travel disimpan sebagai draft' : 'Reimbursement travel dibuat',
                $data->no_reimbursement,
                'reimbursement',
                $data->id,
                ['status' => $status]
            );
            foreach ($request->rates as $key => $value) {
                TravelTripRate::create([
                    'reimbursement_id' => $data->id,
                    'currency' => $value['code'],
                    'rate' => $this->normalizeExchangeRateValue($value['rate'] ?? ''),
                ]);
            }

            $tripRateMap = TravelTripRate::where('reimbursement_id', $data->id)
                ->get()
                ->mapWithKeys(function ($row) {
                    return [strtoupper((string) $row->currency) => (float) $row->rate];
                })
                ->toArray();

            $this->persistTravelDays($request, $data, $tripRateMap);

            $id_main = $data->id;

            // Every day's `total` (and the header's nominal_pengajuan, both set
            // above from the client-submitted Vue total) is untrusted client
            // input -- every other write path in this controller (saveItem,
            // updateItem, updateItemReject, updateItemApproval) already
            // recomputes it server-side from the actual detail rows via this
            // same helper, so a client-side miscalculation can never corrupt
            // what gets stored. store() was the one path skipping that,
            // letting a bad client total through uncorrected until someone
            // happened to open the detail page (whose own repair pass -- see
            // show() -- calls this exact function).
            $this->recomputeAllTravelDayTotalsForReimbursement((int) $id_main);

            $travel_type = DB::select( DB::raw("SELECT travel_type FROM reimbursement WHERE id='$id_main'"))['0']->travel_type;

            if ($travel_type=='Domestic') {
                $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
            } else {
                // $allowance_ = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
                // $rate = DB::select( DB::raw("SELECT rate FROM travel_trip_rates WHERE reimbursement_id='$id_main' AND currency='USD'"))['0']->rate;
                // $allowance = $allowance_ * $rate; 
                $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
            }


            $total_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC'"))['0']->total;
            $allowance_bdc = 0;
            $simcard_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 8"))['0']->total;
            $flight_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 4"))['0']->total;
            $rentalcar_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 3"))['0']->total;
            $hotel_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 1"))['0']->total;
            $toll_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 5"))['0']->total;
            $gasoline_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 7"))['0']->total;
            $taxi_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 2"))['0']->total;
            $train_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 6"))['0']->total;
            $tax_bdc  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC'"))['0']->total;
            $others_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 9"))['0']->total;

            $total_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash'"))['0']->total;
            $allowance_cash = $allowance;
            $simcard_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 8"))['0']->total;
            $flight_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 4"))['0']->total;
            $rentalcar_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 3"))['0']->total;
            $hotel_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 1"))['0']->total;
            $toll_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 5"))['0']->total;
            $gasoline_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 7"))['0']->total;
            $taxi_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 2"))['0']->total;
            $train_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 6"))['0']->total;
            $tax_cash  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash'"))['0']->total;
            $others_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 9"))['0']->total;

            $form_data = array(
                'total_bdc'        =>  $total_bdc ?? 0,
                'allowance_bdc'        =>  $allowance_bdc,
                'simcard_bdc'        =>  $simcard_bdc ?? 0,
                'flight_bdc'        =>  $flight_bdc ?? 0,
                'rentalcar_bdc'        =>  $rentalcar_bdc ?? 0,
                'hotel_bdc'        =>  $hotel_bdc ?? 0,
                'toll_bdc'        =>  $toll_bdc ?? 0,
                'gasoline_bdc'        =>  $gasoline_bdc ?? 0,
                'taxi_bdc'        =>  $taxi_bdc ?? 0,
                'train_bdc'        =>  $train_bdc ?? 0,
                'tax_bdc'        =>  $tax_bdc ?? 0,
                'others_bdc'        =>  $others_bdc ?? 0,
                'total_cash'        =>  $total_cash ?? 0,
                'allowance_cash'        =>  $allowance_cash,
                'simcard_cash'        =>  $simcard_cash ?? 0,
                'flight_cash'        =>  $flight_cash ?? 0,
                'rentalcar_cash'        =>  $rentalcar_cash ?? 0,
                'hotel_cash'        =>  $hotel_cash ?? 0,
                'toll_cash'        =>  $toll_cash ?? 0,
                'gasoline_cash'        =>  $gasoline_cash ?? 0,
                'taxi_cash'        =>  $taxi_cash ?? 0,
                'train_cash'        =>  $train_cash ?? 0,
                'tax_cash'        =>  $tax_cash ?? 0,
                'others_cash'        =>  $others_cash ?? 0,
            ); 
        
            Reimbursement::whereId($id_main)->update($form_data);

            $user = \App\User::where('id', $data->id_user)->first();
            if ($status != 10) {
                $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($user->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $user->name .
                            "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                            $data->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($data->nominal_pengajuan, 0, ',', '.') .
                            "* telah diterima.\n\nSaat ini sedang menunggu Proses Verifikasi oleh Head Department.\n\nTerima kasih.
                            \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-travel/' . $data->id),
                    ])->post();
                
                $id_approval  = $user->id_approval;
                $approval = DB::select(DB::raw("SELECT * FROM users WHERE id='$id_approval'"));

                if (!empty($approval)) {
                    $curl = \Curl::to('https://api.fonnte.com/send')
                        ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                        ->withData([
                            'target' => FonnteMessenger::normalizePhone($approval[0]->phoneNumber),
                            'message' =>
                                "Hai *" .
                                $approval[0]->name .
                                "*,\n\nPengajuan reimbursement nama *".$user->name."* dengan nomor *" .
                                $data->no_reimbursement .
                                "* sebesar *Rp " .
                                number_format($data->nominal_pengajuan, 0, ',', '.') .
                                "* telah diajukan kembali.\n\nSaat ini sedang menunggu Proses *Verifikasi Anda*.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
                                url('/reimbursement-travel/' . $data->id),
                        ])->post();
                }
            }

            DB::commit();

            $id_travel = DB::select(DB::raw("SELECT id FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->id;

            if ($notif!='redirect') {
                $return = redirect()->route('reimbursement-travel.index')->with(['success' => $notif]);
            } else {
                $return = redirect('reimbursement-travel/add-item/'.$id_main.'/?new=1');
            }

            return $this->respondAfterTravelSave($request, $return);

        } catch (ValidationException $e) {
            DB::rollback();
            throw $e;

        } catch(\Exception $e) {
            DB::rollback();
            return $this->respondErrorForTravelSave($request, $e->getMessage(), redirect()->back()->withErrors(['Error '.$e->getMessage()]));

        } catch(\Throwable $e) {
            DB::rollback();
            return $this->respondErrorForTravelSave($request, $e->getMessage(), redirect()->back()->withErrors(['Error '.$e->getMessage()]));
        }
    }

    /**
     * Persists every day (reimburse[i]) of the request -- evidence, OCR/duplicate/refer
     * resolution, day row and expense detail rows -- under an existing Reimbursement.
     * Shared by store() (brand-new submission) and storeDays() (adding days to one).
     */
    private function persistTravelDays(Request $request, $data, array $tripRateMap, ?array $legs = null, array $seedDayInvoiceByKey = []): void
    {
            // $legs: only the days to create (updateAllItems passes the brand-new
            // cards of the edit form, keeping their original form indexes so the
            // uploaded-file keys still line up). $seedDayInvoiceByKey: invoices of
            // the already-saved days, so a new day can "refer" an earlier one.
            $dayInvoiceByKey = $seedDayInvoiceByKey;
            foreach (($legs ?? $request->reimburse) as $key => $value) {
                $tripTypeId = $this->normalizeTripTypeId($value['trip_type_id'] ?? null);
                $payload = [
                    'reimbursement_id' => $data->id,
                    'date' => $value['date'],
                    'purpose' => $value['purpose'],
                    'trip_type_id' => $tripTypeId,
                    'hotel_condition_id' => $this->normalizeHotelConditionId($value['hotel_condition_id'] ?? null, $tripTypeId),
                    'start_time' => $this->normalizeTravelTime($value['start_time'] ?? null, $tripTypeId),
                    'end_time' => $this->normalizeTravelTime($value['end_time'] ?? null, $tripTypeId),
                    'allowance' => $this->normalizeTravelMoneyValue($value['allowance'] ?? ''),
                    'total' => $this->normalizeTravelMoneyValue($value['total'] ?? ''),
                    'merchant_name' => $value['merchant_name'] ?? null,
                ];

                // Evidence/No. Invoice used to be captured as a single file per
                // day (Step 1: Upload Evidence) -- see
                // ReimbursementDuplicateGuard::findSameDayMessRelation() and the
                // Sep 2026 redesign notes on resolveTravelRowInvoiceNumber().
                // Multi-file redesign (Sep 2026): Step 1 now accepts several
                // files per day, each optionally tagged to a specific Expense
                // Detail row via reimburse[i][file_row_tags][] (same index as
                // reimburse[i][files][]; a blank/missing tag means "day-level",
                // same as before -- e.g. one combined invoice covering every
                // line item that day). Tagged files get attached to their own
                // ReimbursementTravelDetail once it's created below, instead of
                // only ever landing on the day (ReimbursementTravel) record.
                $dayUploadFiles = [];      // untagged -> attached to the day
                $rowTaggedFiles = [];      // [row index (string) => UploadedFile[]] -> attached per detail row
                $ocrCandidateFiles = [];   // every file for the day, tagged or not -- one pool for OCR/duplicate/mess-relation checks

                $multiFiles = (array) $request->file('reimburse.'.$key.'.files', []);
                $rowTags = (array) $request->input('reimburse.'.$key.'.file_row_tags', []);
                $fileTypes = (array) $request->input('reimburse.'.$key.'.file_types', []);
                foreach ($multiFiles as $fileIdx => $uploadedFile) {
                    if (!$uploadedFile instanceof UploadedFile) {
                        continue;
                    }
                    // "Supporting Proof" files (emailed confirmation screenshot, ticket,
                    // assignment letter, ...) are attached but never OCR'd /
                    // invoice-checked -- only Invoice/Receipt files are. The choice is
                    // also persisted (doc_type) so approvers can tell the two apart on
                    // the detail page and a later edit doesn't re-OCR a proof.
                    if ($this->rememberDocType($uploadedFile, $fileTypes[$fileIdx] ?? null) !== self::DOC_TYPE_PROOF) {
                        $ocrCandidateFiles[] = $uploadedFile;
                    }
                    $tag = trim((string) ($rowTags[$fileIdx] ?? ''));
                    if ($tag === '') {
                        $dayUploadFiles[] = $uploadedFile;
                    } else {
                        $rowTaggedFiles[$tag][] = $uploadedFile;
                    }
                }

                // Legacy single-file/proof fields, kept for any older client
                // (or entry point) that hasn't picked up the multi-file JS yet.
                $legacyProofFile = $request->file('reimburse.'.$key.'.proof');
                if ($legacyProofFile instanceof UploadedFile) {
                    $dayUploadFiles[] = $legacyProofFile;
                    $ocrCandidateFiles[] = $legacyProofFile;
                }
                $legacyMainFile = $request->file('reimburse.'.$key.'.file');
                if ($legacyMainFile instanceof UploadedFile) {
                    $dayUploadFiles[] = $legacyMainFile;
                    $ocrCandidateFiles[] = $legacyMainFile;
                }

                $this->guardAgainstDuplicateEvidenceFile($ocrCandidateFiles);
                $dayInvoice = $this->resolveTravelRowInvoiceNumber(
                    $ocrCandidateFiles,
                    null,
                    (string) ($value['date'] ?? ''),
                    $value['total'] ?? '',
                    (string) ($value['reference_invoice'] ?? ''),
                    (int) $data->id_user,
                    (int) $data->id,
                    'reimbursement_travel',
                    (string) ($value['no_invoice'] ?? '')
                );
                // Multi-day: "Refer Hari Sebelumnya/Pertama" -- Travel Allowance only,
                // re-using an EARLIER day's evidence of this same submission. Own upload
                // wins; the source must be an earlier day. Expenses get zeroed below
                // exactly like a co-traveler reference.
                $referDayRaw = $value['refer_day'] ?? '';
                if (empty($ocrCandidateFiles) && $referDayRaw !== '' && is_numeric($referDayRaw)
                    && (int) $referDayRaw < (int) $key && isset($dayInvoiceByKey[(int) $referDayRaw])) {
                    $dayInvoice = [
                        'no_invoice' => $dayInvoiceByKey[(int) $referDayRaw],
                        'reference_reimbursement_id' => (int) $data->id,
                    ];
                }
                $dayInvoiceByKey[(int) $key] = $dayInvoice['no_invoice'];
                $payload['no_invoice'] = $dayInvoice['no_invoice'];
                $payload['reference_reimbursement_id'] = $dayInvoice['reference_reimbursement_id'];
                // "Hanya Travel Allowance" day (no evidence, no expense) or a referred day.
                $zeroExpense = $dayInvoice['reference_reimbursement_id'] !== null
                    || (!empty($value['allowance_only']) && empty($ocrCandidateFiles));

                $dt = ReimbursementTravel::create($payload);

                if (!empty($dayUploadFiles)) {
                    $this->appendUploadedAttachments(
                        (int) $data->id,
                        'travel',
                        'reimbursement_travel',
                        (int) $dt->id,
                        $dayUploadFiles
                    );
                }

                foreach ($value['detail'] as $k => $v) {
                    if (isset($v['cost_type_id'])) {

                    $currencyCode = !empty($v['currency']) ? strtoupper(trim((string) $v['currency'])) : 'IDR';
                    // A day resolved via reference-invoice (no own evidence upload)
                    // has nothing of its own to expense -- it's Allowance-only, same
                    // intent as the old per-row zeroExpenseForReferencedRow().
                    $amountValue = $zeroExpense
                        ? 0.0
                        : $this->normalizeTravelAmountValue($v['amount'] ?? '');
                    $rateValue = ($currencyCode === 'IDR') ? 1.0 : ((float) ($tripRateMap[$currencyCode] ?? 0));
                    $computedIdrRate = $zeroExpense
                        ? 0.0
                        : $this->computeDetailIdrRate(
                            $amountValue,
                            $rateValue,
                            $currencyCode,
                            (string) ($v['payment_type'] ?? '')
                        );

                    $payloadDetail = [
                        'reimbursement_id' => $data->id,
                        'reimbursement_travel_id' => $dt->id,
                        'destination' => $v['destination'],
                        'remarks' => $v['remarks'] ?? null,
                        'payment_type' => $v['payment_type'] ?? '',
                        'cost_type_id' => $v['cost_type_id'],
                        'currency' => $currencyCode,
                        'amount' => $amountValue,
                        'idr_rate' => $computedIdrRate,
                        'tax' => $zeroExpense ? 0.0 : $this->normalizeTravelMoneyValue($v['tax'] ?? '0'),
                        // NOT NULL, no default -- evidence now lives at day level (ReimbursementAttachment
                        // against the reimbursement_travel row), this column is intentionally left blank.
                        'evidence' => '',
                    ];

                    $newDetail = ReimbursementTravelDetail::create($payloadDetail);

                    // File(s) tagged to this specific row in Step 1 (e.g. hotel
                    // receipt tagged to the Hotel row, taxi receipt tagged to
                    // the Taxi row) instead of only sitting at day level.
                    if (!empty($rowTaggedFiles[(string) $k])) {
                        $this->appendUploadedAttachments(
                            (int) $data->id,
                            'travel',
                            'reimbursement_travel_details',
                            (int) $newDetail->id,
                            $rowTaggedFiles[(string) $k]
                        );
                    }
                    }
                }
            }
    }

    /**
     * "Add New Item": the create form opened in append mode for an existing
     * reimbursement -- generate/add several days at once, same Step 1/2/3 form.
     */
    public function addDaysForm($id_main)
    {
        $reimbursement = Reimbursement::findOrFail($id_main);
        if ((int) $reimbursement->reimbursement_type !== 2 || !$this->canManageTravelTabs($reimbursement)) {
            return redirect()->route('reimbursement-travel.index')->withErrors(['You do not have access to add days to this submission at its current status.']);
        }

        $isOverseas = strtolower((string) $reimbursement->travel_type) !== 'domestic';
        $tripTypes = $isOverseas
            ? TravelTripType::where('type', 'INTERNATIONAL')->where('is_show', 1)->get()
            : TravelTripType::where('type', 'LOCAL')->get();

        return view($isOverseas ? 'reimbursement-travel.create-overseas' : 'reimbursement-travel.create', [
            'trip_types' => $tripTypes,
            'types' => TravelType::get(),
            'hotel_conditions' => TravelHotelCondition::get(),
            'not_stay_hotel_condition_id' => $this->resolveNotStayHotelConditionId(),
            'travelEntertainmentOcrEnabled' => \App\AppSetting::isTravelOcrCheckEnabled(),
            'appendTo' => $reimbursement,
            'appendRates' => TravelTripRate::where('reimbursement_id', $reimbursement->id)->get(['currency', 'rate']),
        ]);
    }

    public function storeDays(Request $request, $id_main)
    {
        $reimbursement = Reimbursement::findOrFail($id_main);
        if ((int) $reimbursement->reimbursement_type !== 2 || !$this->canManageTravelTabs($reimbursement)) {
            return redirect()->route('reimbursement-travel.index')->withErrors(['You do not have access to add days to this submission at its current status.']);
        }

        $this->guardAgainstTruncatedFormFields();
        $this->guardAgainstTruncatedUploads($request);
        $this->guardAgainstDuplicateInvoiceWithinSubmission($this->collectAllSubmissionFiles($request));

        DB::beginTransaction();
        try {
            $tripRateMap = TravelTripRate::where('reimbursement_id', $reimbursement->id)
                ->get()
                ->mapWithKeys(function ($row) {
                    return [strtoupper((string) $row->currency) => (float) $row->rate];
                })
                ->toArray();

            $this->persistTravelDays($request, $reimbursement, $tripRateMap);
            $this->recomputeAllTravelDayTotalsForReimbursement((int) $reimbursement->id);
            $this->recalculateTravelSummary((int) $reimbursement->id);

            ActivityLogger::log(
                'reimbursement-travel',
                'update',
                'Days added to reimbursement travel',
                $reimbursement->no_reimbursement,
                'reimbursement',
                $reimbursement->id,
                ['added_days' => count((array) $request->input('reimburse', []))]
            );

            DB::commit();

            // Draft keeps the user on the form so they can carry on editing;
            // a real submit is finished work, so it returns to the list where
            // the submission can be seen with its new status.
            $actions = $this->parseTravelFormActions();
            $isDraft = (bool) ($actions['save_draft'] ?? false)
                || (bool) ($actions['save_item'] ?? false);

            $return = $isDraft
                ? redirect('reimbursement-travel/add-item/' . $reimbursement->id)
                    ->with(['success' => 'Draft saved'])
                : redirect()->route('reimbursement-travel.index')
                    ->with(['success' => 'Days successfully added']);

            return $this->respondAfterTravelSave($request, $return);
        } catch (ValidationException $e) {
            DB::rollback();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollback();
            return $this->respondErrorForTravelSave($request, $e->getMessage(), redirect()->back()->withErrors(['Error ' . $e->getMessage()]));
        }
    }


    public function saveItem(Request $request, $id_main)
    {

        DB::beginTransaction();

        $currentStatus = (int) (Reimbursement::whereId($id_main)->value('status') ?? 0);

        $actions = $this->applyTravelFormActionFallback($currentStatus, $this->parseTravelFormActions());
        $isSave = $actions['save'];
        $isSaveDraft = $actions['save_draft'];
        $isSaveItem = $actions['save_item'];
        $isSaveAgain = $actions['save_again'];

        $resolved = $this->resolveTravelItemSaveStatus($currentStatus, $actions);
        $status = $resolved['status'];
        $notif = $resolved['notif'];
        $sendSubmissionNotifications = $resolved['sendSubmissionNotifications'];


        try {
            $allowIncomplete = $isSaveDraft || $isSaveItem;
            $this->validateTravelReimbursementItemRequest($request, $allowIncomplete);

            $remark = $request->remark;
            $reimbursement_department_id = $request->reimbursement_department_id;
            
            //Update table reimbursement
            
            $form_data = array(
                'remark'        =>  $request->remark,
                'reimbursement_department_id'        =>  $request->reimbursement_department_id,
            );
            if (!$allowIncomplete || trim((string) $request->date) !== '') {
                $form_data['date'] = $request->date;
            }
            
            Reimbursement::whereId($id_main)->update($form_data);

            $this->syncTripRatesFromMainForm($request, (int) $id_main);

            $tripRateMap = TravelTripRate::where('reimbursement_id', $id_main)
                ->get()
                ->mapWithKeys(function ($row) {
                    return [strtoupper((string) $row->currency) => (float) $row->rate];
                })
                ->toArray();

            $transactionDate = trim((string) $request->date);
            $purpose = trim((string) ($request->purpose ?? ''));
            $tripTypeRaw = trim((string) ($request->trip_type_id ?? ''));
            $allowanceRaw = trim((string) ($request->allowance ?? ''));
            $costTypeRows = is_array($request->cost_type_id) ? $request->cost_type_id : [];
            $destinationRows = is_array($request->destination) ? $request->destination : [];
            $currencyRows = is_array($request->currency) ? $request->currency : [];
            $amountRows = is_array($request->amount) ? $request->amount : [];
            $paymentRows = is_array($request->payment_type) ? $request->payment_type : [];
            $taxRows = is_array($request->tax) ? $request->tax : [];
            $maxRows = max(
                count($costTypeRows),
                count($destinationRows),
                count($currencyRows),
                count($amountRows),
                count($paymentRows),
                count($taxRows)
            );
            $hasDetailInput = false;
            for ($ri = 0; $ri < $maxRows; $ri++) {
                $hasUploadedEvidence = count($this->getUploadedFilesByRow($request, $ri)) > 0;
                $hasAnyField =
                    trim((string) ($costTypeRows[$ri] ?? '')) !== '' ||
                    trim((string) ($destinationRows[$ri] ?? '')) !== '' ||
                    trim((string) ($currencyRows[$ri] ?? '')) !== '' ||
                    trim((string) ($amountRows[$ri] ?? '')) !== '' ||
                    trim((string) ($paymentRows[$ri] ?? '')) !== '' ||
                    trim((string) ($taxRows[$ri] ?? '')) !== '';
                if ($hasAnyField || $hasUploadedEvidence) {
                    $hasDetailInput = true;
                    break;
                }
            }
            $hasMeaningfulHeader = ($purpose !== '' || $tripTypeRaw !== '' || $allowanceRaw !== '');
            $hasMeaningfulInput = $hasMeaningfulHeader || $hasDetailInput;

            $shouldCreateTravelRow = true;
            if ($allowIncomplete && $transactionDate === '') {
                if ($hasMeaningfulInput) {
                    throw ValidationException::withMessages([
                        'date' => 'Tanggal transaksi wajib diisi sebelum item dapat disimpan.',
                    ]);
                }
                $shouldCreateTravelRow = false;
            }

            $id_detail = null;
            if ($shouldCreateTravelRow) {
                $form_travel = array(
                    'reimbursement_id'        =>  $id_main,
                    'date'        =>  $request->date,
                    'purpose'        =>  $request->purpose,
                    'trip_type_id'        =>  $this->normalizeTripTypeId($request->trip_type_id),
                    'hotel_condition_id'        =>  $this->normalizeHotelConditionId($request->hotel_condition_id, $request->trip_type_id),
                    'start_time'        =>  $this->normalizeTravelTime($request->start_time, $request->trip_type_id),
                    'end_time'        =>  $this->normalizeTravelTime($request->end_time, $request->trip_type_id),
                    'allowance'        =>  $this->resolveTravelAllowanceForSave($request, (int) $id_main),
                    'total'        =>  $this->normalizeTravelMoneyValue($request->nominal_pengajuan ?? ''),
                );

                DB::table('reimbursement_travel')->insert($form_travel);
                $id_detail = DB::select(DB::raw("SELECT max(id) as id_max FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->id_max;
            }

            $currencies = is_array($request->currency) ? $request->currency : [];
            $count_ = count($currencies);
            $draftFallbackCostTypeId = (int) (TravelType::min('id') ?: 0);
            $ownerUserId = (int) (Reimbursement::whereId($id_main)->value('id_user') ?? 0);

            for ($i=0; $i < $count_; $i++) {
                if (!$id_detail) {
                    break;
                }
                $costTypeId = isset($request->cost_type_id[$i]) ? trim((string) $request->cost_type_id[$i]) : '';
                $hasUploadedEvidence = count($this->getUploadedFilesByRow($request, $i)) > 0;
                if ($costTypeId === '') {
                    if ($allowIncomplete && $hasUploadedEvidence && $draftFallbackCostTypeId > 0) {
                        $costTypeId = (string) $draftFallbackCostTypeId;
                    } else {
                    continue;
                    }
                }

                $oldDetailId = 0;
                $legacyEvidence = '';
                $id_detail_ = $request->id_detail[$i] ?? '';
                if ($id_detail_ !== '' && ctype_digit((string) $id_detail_)) {
                    $oldDetailId = (int) $id_detail_;
                    $rowEv = DB::select(
                        'SELECT evidence FROM reimbursement_travel_details WHERE id = ? LIMIT 1',
                        [$oldDetailId]
                    );
                    $legacyEvidence = !empty($rowEv) ? ($rowEv[0]->evidence ?? '') : '';
                }

                $currencyCode = strtoupper(trim((string) ($request->currency[$i] ?? '')));
                if ($currencyCode === '') {
                    $currencyCode = 'IDR';
                }
                $amountValue = $this->normalizeTravelAmountValue($request->amount[$i] ?? '');

                $this->guardAgainstDuplicateEvidenceFile($this->getUploadedFilesByRow($request, $i));
                $rowInvoice = $this->resolveTravelRowInvoiceNumber(
                    $this->getUploadedFilesByRow($request, $i),
                    $oldDetailId > 0 ? $oldDetailId : null,
                    (string) $request->date,
                    $request->amount[$i] ?? '',
                    (string) ($request->reference_invoice[$i] ?? ''),
                    $ownerUserId,
                    (int) $id_main
                );

                $new = new ReimbursementTravelDetail;
                $new->reimbursement_id = $id_main;
                $new->reimbursement_travel_id = $id_detail;
                $new->cost_type_id = (int) $costTypeId;
                $new->destination = $request->destination[$i] ?? '';
                $new->remarks = $request->remarks[$i] ?? null;
                $new->payment_type = $request->payment_type[$i] ?? '';
                $new->no_invoice = $rowInvoice['no_invoice'];
                $new->reference_reimbursement_id = $rowInvoice['reference_reimbursement_id'];
                $rateValue = ($currencyCode === 'IDR') ? 1.0 : ((float) ($tripRateMap[$currencyCode] ?? 0));
                $computedIdrRate = $this->computeDetailIdrRate(
                    $amountValue,
                    $rateValue,
                    $currencyCode,
                    (string) ($request->payment_type[$i] ?? '')
                );

                $new->currency = $currencyCode;
                $new->amount = $amountValue;
                $new->idr_rate = $computedIdrRate;
                $new->tax = $this->normalizeTravelMoneyValue($request->tax[$i] ?? '0');
                $this->zeroExpenseForReferencedRow($new, $rowInvoice);
                $new->evidence = '';
                $new->status = 1;
                $new->save();

                $allAttachmentNames = $this->syncAttachmentsFromPreviousDetail(
                    $request,
                    $i,
                    (int) $id_main,
                    'travel',
                    'reimbursement_travel_details',
                    $oldDetailId,
                    (int) $new->id,
                    $legacyEvidence
                );
                $new->evidence = $allAttachmentNames[0] ?? '';
                $new->save();
            }

            if ($id_detail) {
                $this->syncTravelDayTotalAfterDetailsSave((int) $id_detail);
            }

            $total  = DB::select( DB::raw("SELECT sum(total) as total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
            
            $form_data = array(
                'status'        =>  $status,
                'nominal_pengajuan' =>  $this->normalizeTravelMoneyValue($total ?? ''),
            );
            
            Reimbursement::where('id', $id_main)->update($form_data);

            $id_max = DB::select( DB::raw("SELECT max(id) as id_max FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->id_max;
            $travel_type = Reimbursement::whereKey($id_main)->value('travel_type');
            if ($travel_type === null) {
                DB::rollBack();

                return redirect()->back()->withErrors(['Reimbursement tidak ditemukan atau sudah dihapus.']);
            }

            if ($travel_type=='Domestic') {
                $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
            } else {
                // $allowance_ = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
                // $rate = DB::select( DB::raw("SELECT rate FROM travel_trip_rates WHERE reimbursement_id='$id_main' AND currency='USD'"))['0']->rate;
                // $allowance = $allowance_ * $rate; 
                $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
            }


            $total_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC'"))['0']->total;
            $allowance_bdc = 0;
            $simcard_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 8"))['0']->total;
            $flight_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 4"))['0']->total;
            $rentalcar_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 3"))['0']->total;
            $hotel_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 1"))['0']->total;
            $toll_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 5"))['0']->total;
            $gasoline_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 7"))['0']->total;
            $taxi_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 2"))['0']->total;
            $train_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 6"))['0']->total;
            $tax_bdc  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC'"))['0']->total;
            $others_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 9"))['0']->total;

            $total_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash'"))['0']->total;
            $allowance_cash = $allowance;
            $simcard_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 8"))['0']->total;
            $flight_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 4"))['0']->total;
            $rentalcar_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 3"))['0']->total;
            $hotel_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 1"))['0']->total;
            $toll_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 5"))['0']->total;
            $gasoline_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 7"))['0']->total;
            $taxi_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 2"))['0']->total;
            $train_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 6"))['0']->total;
            $tax_cash  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash'"))['0']->total;
            $others_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 9"))['0']->total;

            $total  = DB::select( DB::raw("SELECT sum(total) as total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;

            $form_data = array(
                'total_bdc'        =>  $total_bdc ?? 0,
                'allowance_bdc'        =>  $allowance_bdc,
                'simcard_bdc'        =>  $simcard_bdc ?? 0,
                'flight_bdc'        =>  $flight_bdc ?? 0,
                'rentalcar_bdc'        =>  $rentalcar_bdc ?? 0,
                'hotel_bdc'        =>  $hotel_bdc ?? 0,
                'toll_bdc'        =>  $toll_bdc ?? 0,
                'gasoline_bdc'        =>  $gasoline_bdc ?? 0,
                'taxi_bdc'        =>  $taxi_bdc ?? 0,
                'train_bdc'        =>  $train_bdc ?? 0,
                'tax_bdc'        =>  $tax_bdc ?? 0,
                'others_bdc'        =>  $others_bdc ?? 0,
                'total_cash'        =>  $total_cash ?? 0,
                'allowance_cash'        =>  $allowance_cash,
                'simcard_cash'        =>  $simcard_cash ?? 0,
                'flight_cash'        =>  $flight_cash ?? 0,
                'rentalcar_cash'        =>  $rentalcar_cash ?? 0,
                'hotel_cash'        =>  $hotel_cash ?? 0,
                'toll_cash'        =>  $toll_cash ?? 0,
                'gasoline_cash'        =>  $gasoline_cash ?? 0,
                'taxi_cash'        =>  $taxi_cash ?? 0,
                'train_cash'        =>  $train_cash ?? 0,
                'tax_cash'        =>  $tax_cash ?? 0,
                'others_cash'        =>  $others_cash ?? 0,
                'status'        =>  $status,
                'nominal_pengajuan' =>  $this->normalizeTravelMoneyValue($total ?? ''),
            ); 
        
            Reimbursement::whereId($id_main)->update($form_data);
            $data = Reimbursement::find($id_main);
            $user = \App\User::where('id', $data->id_user)->first();
            if ($sendSubmissionNotifications) {
                $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($user->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $user->name .
                            "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                            $data->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($data->nominal_pengajuan, 0, ',', '.') .
                            "* telah diterima.\n\nSaat ini sedang menunggu Proses Verifikasi oleh Head Department.\n\nTerima kasih.
                            \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-travel/' . $data->id),
                    ])->post();
                
                $id_approval  = $user->id_approval;
                $approval = DB::select(DB::raw("SELECT * FROM users WHERE id='$id_approval'"));

                if (!empty($approval)) {
                    $curl = \Curl::to('https://api.fonnte.com/send')
                        ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                        ->withData([
                            'target' => FonnteMessenger::normalizePhone($approval[0]->phoneNumber),
                            'message' =>
                                "Hai *" .
                                $approval[0]->name .
                                "*,\n\nPengajuan reimbursement nama *".$user->name."* dengan nomor *" .
                                $data->no_reimbursement .
                                "* sebesar *Rp " .
                                number_format($data->nominal_pengajuan, 0, ',', '.') .
                                "* telah diajukan kembali.\n\nSaat ini sedang menunggu Proses *Verifikasi Anda*.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
                                url('/reimbursement-travel/' . $data->id),
                        ])->post();
                }
            }

            DB::commit();

            $id_travel = DB::select(DB::raw("SELECT id FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->id;

            if ($notif!='redirect') {
                $return = redirect()->route('reimbursement-travel.index')->with(['success' => $notif]);
            } else {
                $return = redirect('reimbursement-travel/add-item/'.$id_main.'/?new=1');
            }

            return $this->respondAfterTravelSave($request, $return);

        } catch (ValidationException $e) {
            DB::rollback();
            throw $e;

        } catch(\Exception $e) {
            DB::rollback();
            return $this->respondErrorForTravelSave($request, $e->getMessage(), redirect()->back()->withErrors(['Error '.$e->getMessage()]));

        } catch(\Throwable $e) {
            DB::rollback();
            return $this->respondErrorForTravelSave($request, $e->getMessage(), redirect()->back()->withErrors(['Error '.$e->getMessage()]));
        }


    }

    public function show($id)
    {
        $this->repairTripRatesFromStoredAllowances((int) $id);
        $this->recomputeAllTravelDayTotalsForReimbursement((int) $id);
        $this->repairOrphanedTravelAttachmentsForReimbursement((int) $id);

        $data = Reimbursement::find($id);
        $cek  = DB::select( DB::raw("SELECT total_bdc,total_cash, allowance_cash, metode_allowance, metode_cash FROM reimbursement WHERE id = '$id'"));
        $row = $cek[0] ?? null;
        $bdc = $row->total_bdc ?? 0;
        $cash = $row->total_cash ?? 0;
        $allowance = $row->allowance_cash ?? 0;
        $metode_allowance = $this->resolveListkasbankName($row ? $row->metode_allowance : null);
        $metode_cash = $this->resolveListkasbankName($row ? $row->metode_cash : null);

        return view('reimbursement-travel.detail',[
            'data' => $data,
            'bdc' => $bdc,
            'cash' => $cash,
            'allowance' => $allowance,
            'metode_allowance' => $metode_allowance,
            'metode_cash' => $metode_cash,
        ]);
    }

    public function addItem(Request $request, $id_main, $id_travel)
    {
        $data  = DB::select( DB::raw("SELECT * FROM reimbursement WHERE id='$id_main'"));
        if (empty($data)) {
            return redirect()->route('reimbursement-travel.index')->withErrors(['Data reimbursement tidak ditemukan.']);
        }
        if (!$this->travelEditAuthorized($data['0'])) {
            return redirect()->route('reimbursement-travel.show', $id_main);
        }
        $travel_type = $data['0']->travel_type;
        if ($travel_type == 'Domestic') {
            $tripTypes = TravelTripType::where('type','LOCAL')->get();
            $file = 'add-item';
        } else {
            $tripTypes = TravelTripType::where('type','INTERNATIONAL')->where('is_show', 1)->get();
            $file = 'add-item-overseas';
        }
        
        $types = TravelType::get();
        $hotelCondition = TravelHotelCondition::get();
        $itemQuery = DB::table('reimbursement_travel')->where('reimbursement_id', $id_main);
        $itemQuery->orderBy('id', 'asc');
        $item = $itemQuery->get()->toArray();
        $id_reimb = $data['0']->id;
        $id_travel_int = (int) $id_travel;
        $data_travel  = $id_travel_int > 0
            ? DB::select(DB::raw("SELECT * FROM reimbursement_travel WHERE id='$id_travel'"))
            : [];
        if ($id_travel_int <= 0 || empty($data_travel)) {
            $fallback = url('reimbursement-travel/add-item/' . $id_main);
            if (!empty($item)) {
                $fallback = url('reimbursement-travel/add-item/' . $id_main . '/' . $item[0]->id);
            }
            if ($request->query('rt_partial') === '1' || $request->header('X-RT-Partial') === '1') {
                $q = strpos($fallback, '?') !== false ? '&' : '?';

                return redirect($fallback . $q . 'rt_partial=1');
            }
            return redirect($fallback);
        }

        $this->ensureDefaultTripRates((int) $id_main, (string) $travel_type);
        foreach ($data_travel as $travelRow) {
            $this->repairCorruptTravelAllowance($travelRow, (int) $id_main);
        }

        $this->repairTripRatesFromStoredAllowances((int) $id_main);
        $this->recomputeAllTravelDayTotalsForReimbursement((int) $id_main);
        $this->repairOrphanedTravelAttachmentsForReimbursement((int) $id_main);

        $data_travel  = DB::select(DB::raw("SELECT * FROM reimbursement_travel WHERE id='$id_travel'"));
        $travel_trip  = DB::select(DB::raw("SELECT * FROM travel_trip_rates WHERE reimbursement_id='$id_main'"));
        $id_detail = $id_travel;
        $travel_detail  = DB::select(DB::raw("SELECT * FROM reimbursement_travel_details WHERE reimbursement_travel_id='$id_detail' AND status='1' ORDER BY id ASC"));
        if ($this->attachmentTableReady()) {
            foreach ($travel_detail as $detailRow) {
                $this->ensureLegacyAttachmentMigrated(
                    (int) $id_main,
                    'travel',
                    'reimbursement_travel_details',
                    (int) ($detailRow->id ?? 0),
                    (string) ($detailRow->evidence ?? '')
                );
            }
        }
        $currency  = DB::select( DB::raw("SELECT * FROM travel_trip_rates WHERE reimbursement_id='$id_reimb' "));

        // All-days payload for the create-style collapsible edit UI
        // (add-item/add-item-overseas now render every day vertically instead
        // of one tab pane at a time -- see updateAllItems for the matching
        // single-submit save endpoint).
        $allTravelDays = DB::table('reimbursement_travel')
            ->where('reimbursement_id', (int) $id_main)
            ->orderBy('id', 'asc')
            ->get();
        $editDays = $this->buildTravelEditDaysPayload(
            (int) $id_main,
            $allTravelDays,
            (int) ($data['0']->id_user ?? 0),
            (int) $id_travel
        );
        $editRates = collect($travel_trip)->map(function ($r) {
            return [
                'code' => strtoupper((string) ($r->currency ?? '')),
                'rate' => $this->formatTravelRateForEditForm($r->rate ?? 0),
            ];
        })->values()->all();
        if (empty($editRates)) {
            $editRates = [['code' => 'IDR', 'rate' => '1,00']];
        }

        $payload = [
            "trip_types" => $tripTypes,
            "types" => $types,
            "hotel_conditions" => $hotelCondition,
            "not_stay_hotel_condition_id" => $this->resolveNotStayHotelConditionId(),
            "data" => $data,
            "data_travel" => $data_travel,
            "travel_trip" => $travel_trip,
            "travel_detail" => $travel_detail,
            "currency" => $currency,
            "data_item" => $item,
            "travel_type" => $travel_type,
            "is_overseas" => ($travel_type !== 'Domestic'),
            "travelEntertainmentOcrEnabled" => \App\AppSetting::isTravelOcrCheckEnabled(),
            "editDays" => $editDays,
            "editRates" => $editRates,
            "activeDayId" => (int) $id_travel,
        ];

        if ($request->query('rt_partial') === '1' || $request->header('X-RT-Partial') === '1') {
            return response()->view('reimbursement-travel.partials.travel-item-pane', $payload);
        }

        return view('reimbursement-travel.'.$file.'', $payload);
    }

    /**
     * Format a stored money float for the edit form's Vue models (same
     * German-style display the create form's maskMoney produces).
     */
    private function formatTravelMoneyForEditForm($value): string
    {
        return number_format((float) ($value ?? 0), 2, ',', '.');
    }

    /**
     * Amount column default for the edit form: no comma at all -- truly
     * blank when there is no value yet, plain "0" for zero (never "0,00").
     * Both parse back to 0 everywhere (maskMoney focus handler, JS
     * parseTravelMoney, normalizeTravelAmountValue) and "0" still satisfies
     * the non-empty validator for filled rows.
     */
    private function formatTravelAmountForEditForm($value): string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return '';
        }
        if (abs((float) $value) < 0.00001) {
            return '0';
        }
        return number_format((float) $value, 2, ',', '.');
    }

    private function formatTravelRateForEditForm($value): string
    {
        return number_format((float) ($value ?? 0), 2, ',', '.');
    }

    private function travelEditAttachmentUrl(string $fileName): string
    {
        return url('images/file_bukti/' . $fileName);
    }

    private function travelEditAttachmentIsPdf($attachment): bool
    {
        $mime = strtolower((string) ($attachment->mime_type ?? ''));
        if (strpos($mime, 'pdf') !== false) {
            return true;
        }
        return strtolower((string) pathinfo((string) ($attachment->file_name ?? ''), PATHINFO_EXTENSION)) === 'pdf';
    }

    /**
     * Build the prefilled day cards for the create-style collapsible edit UI
     * (add-item/add-item-overseas). Existing attachments are folded into each
     * day's existingFiles list (day-level files carry rowTag '', row files
     * carry their detail index) so the create form's chips, row-tags and
     * previews work unchanged; brand-new uploads travel the exact same hidden
     * inputs as a fresh submission (reimburse[i][files][] + file_row_tags +
     * file_types).
     *
     * @param \Illuminate\Support\Collection|array $allDays reimbursement_travel rows, id ascending
     */
    private function buildTravelEditDaysPayload(int $idMain, $allDays, int $ownerUserId, int $activeDayId): array
    {
        $typeMap = TravelType::get()->keyBy('id');
        $days = [];
        $invoiceByIndex = [];
        $evidenceByIndex = [];   // [day index => bool] the day has stored files of its own

        foreach ($allDays as $index => $d) {
            $dayId = (int) ($d->id ?? 0);
            $details = DB::table('reimbursement_travel_details')
                ->where('reimbursement_travel_id', $dayId)
                ->where('status', '1')
                ->orderBy('id', 'asc')
                ->get();

            $detailModels = [];
            $hasNonZeroAmount = false;
            foreach ($details as $j => $row) {
                $amount = (float) ($row->amount ?? 0);
                if (abs($amount) > 0.00001) {
                    $hasNonZeroAmount = true;
                }
                $detailModels[] = [
                    'id_detail' => (int) ($row->id ?? 0),
                    'cost_type' => (string) ($row->cost_type_id ?? ''),
                    'destination' => (string) ($row->destination ?? ''),
                    'remarks' => (string) ($row->remarks ?? ''),
                    'currency' => strtoupper(trim((string) ($row->currency ?? ''))) ?: 'IDR',
                    'amount' => $this->formatTravelAmountForEditForm($row->amount ?? null),
                    'tax' => $this->formatTravelMoneyForEditForm($row->tax ?? 0),
                    'idr_rate' => $this->formatTravelMoneyForEditForm($row->idr_rate ?? 0),
                    'payment_type' => (string) ($row->payment_type ?? ''),
                    'code' => (string) ($typeMap->get($row->cost_type_id)->type ?? ''),
                ];
            }

            $existingFiles = [];
            if ($this->attachmentTableReady()) {
                $dayAttachments = ReimbursementAttachment::where('detail_type', 'reimbursement_travel')
                    ->where('detail_id', $dayId)
                    ->orderBy('id')
                    ->get();
                foreach ($dayAttachments as $att) {
                    $existingFiles[] = $this->travelEditFileEntry($att, '');
                }
                foreach ($details as $j => $row) {
                    $rowAttachments = ReimbursementAttachment::where('detail_type', 'reimbursement_travel_details')
                        ->where('detail_id', (int) ($row->id ?? 0))
                        ->orderBy('id')
                        ->get();
                    foreach ($rowAttachments as $att) {
                        $existingFiles[] = $this->travelEditFileEntry($att, (string) $j);
                    }
                }
            }

            // Multi-day refer: this day reuses an earlier day's document when
            // it points at this same submission with a matching invoice.
            $referDay = null;
            $referenceId = $d->reference_reimbursement_id ?? null;
            $dayInvoice = trim((string) ($d->no_invoice ?? ''));
            // A refer is recognised by the self-reference alone: the day's
            // invoice number may legitimately be blank (OCR unavailable, or a
            // receipt without a number), and requiring it made a saved refer
            // vanish from the form after every Draft, forcing "refer ulang"
            // (Oct 2026 report, draft #1910).
            if ($referenceId !== null && (int) $referenceId === $idMain) {
                if ($dayInvoice !== '') {
                    foreach ($invoiceByIndex as $srcIdx => $srcInvoice) {
                        if ($srcInvoice !== '' && $srcInvoice === $dayInvoice) {
                            $referDay = $srcIdx;
                            break;
                        }
                    }
                }
                if ($referDay === null) {
                    // Fallback: the source day's invoice may have been edited
                    // after this refer was saved, so the string match above
                    // fails even though the linkage is still valid. Point at
                    // the earliest earlier day carrying evidence instead of
                    // dropping the refer state -- dropping it forced a
                    // "refer ulang" on untouched days and, on save, wiped
                    // the linkage server-side (Oct 2026 report: editing day
                    // 1 orphaned days 2 & 3).
                    foreach ($invoiceByIndex as $srcIdx => $srcInvoice) {
                        if ($srcInvoice !== '') {
                            $referDay = $srcIdx;
                            break;
                        }
                    }
                }
                if ($referDay === null) {
                    // No earlier day carries an invoice number at all: point at
                    // the earliest earlier day that has stored evidence.
                    foreach ($evidenceByIndex as $srcIdx => $hasEvidence) {
                        if ($hasEvidence) {
                            $referDay = $srcIdx;
                            break;
                        }
                    }
                }
            }
            $invoiceByIndex[$index] = $dayInvoice;
            $evidenceByIndex[$index] = !empty($existingFiles);

            // Same-trip co-traveler reference (another submission's invoice).
            $sameTripRef = null;
            $referenceInvoice = '';
            if ($referenceId !== null && (int) $referenceId !== $idMain) {
                $referenceInvoice = $dayInvoice;
                $ownerName = '-';
                $ticketNumber = '-';
                try {
                    $ownerReimb = Reimbursement::find((int) $referenceId);
                    if ($ownerReimb) {
                        $ticketNumber = (string) ($ownerReimb->no_reimbursement ?? '-');
                        $ownerUser = User::find((int) ($ownerReimb->id_user ?? 0));
                        if ($ownerUser) {
                            $ownerName = (string) ($ownerUser->name ?? '-');
                        }
                    }
                } catch (\Throwable $e) {
                    // keep fallbacks
                }
                $sameTripRef = [
                    'no_invoice' => $dayInvoice,
                    'owner_name' => $ownerName,
                    'ticket_number' => $ticketNumber,
                ];
            }

            $tripId = $d->trip_type_id ?? '';
            if ($tripId === null || $tripId === '') {
                $tripId = '0';
            }
            $hotelConditionId = $d->hotel_condition_id ?? '';
            if ($hotelConditionId === null || $hotelConditionId === '') {
                $hotelConditionId = $this->resolveNotStayHotelConditionId();
            }
            $days[] = [
                'travel_id' => $dayId,
                'trip' => (string) $tripId,
                'hotel_condition' => (string) $hotelConditionId,
                'trip_allowance' => $this->formatTravelMoneyForEditForm($d->allowance ?? 0),
                'travel_time' => (string) ($d->travel_time ?? ''),
                'start_time' => $d->start_time ? substr((string) $d->start_time, 0, 5) : null,
                'end_time' => $d->end_time ? substr((string) $d->end_time, 0, 5) : null,
                'date' => $d->date ? date('Y-m-d', strtotime((string) $d->date)) : null,
                'purpose' => (string) ($d->purpose ?? ''),
                'collapsed' => $dayId !== $activeDayId,
                'dayFiles' => [],
                'existingFiles' => $existingFiles,
                'referenceInvoice' => $referenceInvoice,
                'referDay' => $referDay,
                // Read the stored choice. Rows saved before the allowance_only
                // column existed fall back to the old guess (no evidence, some
                // expense rows, every amount zero) so historical days still
                // show the box ticked where it clearly applied.
                'allowanceOnly' => isset($d->allowance_only)
                    ? (bool) $d->allowance_only
                    : (empty($existingFiles) && !empty($detailModels) && !$hasNonZeroAmount),
                'uploadType' => 'invoice',
                'sameTripRef' => $sameTripRef,
                'referenceFeedback' => ['message' => '', 'color' => ''],
                'ocrStatus' => null,
                'ocrSummary' => null,
                'ocrEditing' => false,
                'messRelation' => null,
                'details' => $detailModels,
                'total' => $this->formatTravelMoneyForEditForm($d->total ?? 0),
            ];
        }

        // Fall back to the first card expanded when the URL's travel id is gone.
        $hasActive = false;
        foreach ($days as $day) {
            if (!$day['collapsed']) {
                $hasActive = true;
                break;
            }
        }
        if (!$hasActive && !empty($days)) {
            $days[0]['collapsed'] = false;
        }

        return $days;
    }

    private function travelEditFileEntry($attachment, string $rowTag): array
    {
        $fileName = (string) ($attachment->file_name ?? '');
        $isPdf = $this->travelEditAttachmentIsPdf($attachment);

        return [
            'uid' => 'ex-' . (int) ($attachment->id ?? 0),
            'existingId' => (int) ($attachment->id ?? 0),
            'existingUrl' => $this->travelEditAttachmentUrl($fileName),
            'name' => (string) ($attachment->original_name ?: $fileName),
            'dataUrl' => $isPdf ? null : $this->travelEditAttachmentUrl($fileName),
            'isPdf' => $isPdf,
            'rowTag' => $rowTag,
            // The stored choice, not an assumption: a supporting proof reopened in
            // edit used to come back as "invoice" and get re-OCR'd on save.
            'docType' => $this->normalizeDocType($attachment->doc_type ?? null),
        ];
    }

    /**
     * Single-submit save for the create-style collapsible edit UI
     * (add-item/add-item-overseas). Payload mirrors store()'s nested
     * reimburse[i] shape plus travel_id per day, id_detail per row and
     * keep_attachment_ids for already-stored files; per-day and per-row
     * handling mirrors updateItem()/persistTravelDays().
     */
    public function updateAllItems(Request $request, $id_main)
    {
        $id_main = (int) $id_main;
        $main = Reimbursement::find($id_main);
        if (!$main) {
            return redirect()->route('reimbursement-travel.index')->withErrors(['Data reimbursement tidak ditemukan.']);
        }
        $currentStatus = (int) ($main->status ?? 0);
        $ownerUserId = (int) ($main->id_user ?? 0);

        // Validate BEFORE building $return. RedirectResponse::with() calls
        // session()->flash() immediately, not when the response is sent, so
        // preparing the success redirect first left a "success" message in the
        // session even when validation then threw -- the form came back with
        // the red error AND a green "Successfully Submitted" popup, for a
        // submission that was never saved (Oct 2026 bug report).
        $this->guardAgainstTruncatedFormFields();
        $isFinalSubmit = !isset($_POST['save_draft']) && !isset($_POST['save_item']);
        // $id_main excluded: re-saving this submission must not collide with
        // the trip days it already owns.
        $this->validateTravelSubmissionRequest($request, $isFinalSubmit, $id_main);
        $this->guardAgainstTruncatedUploads($request);
        $this->guardAgainstDuplicateInvoiceWithinSubmission($this->collectAllSubmissionFiles($request));

        if ((int) $request->input('id_user') == (int) $request->input('id_editor')) {
            $actions = $this->applyTravelFormActionFallback($currentStatus, $this->parseTravelFormActions());
            $resolved = $this->resolveTravelItemSaveStatus($currentStatus, $actions);
            $status = $resolved['status'];
            $sendSubmissionNotifications = $resolved['sendSubmissionNotifications'];

            // Draft stays on the form -- the user is still working on it.
            // Everything else (Submit, Submit Again, and a plain Update) is
            // finished work, so it returns to THIS submission's detail page:
            // the user sees the result of what they just saved. Update used to
            // fall through to the add-item page, leaving them on the edit
            // screen with no sign anything had happened (Oct 2026 report).
            $isDraftSave = (bool) ($actions['save_draft'] ?? false);

            if ($resolved['notif'] === 'redirect') {
                $return = redirect('reimbursement-travel/add-days/' . $id_main);
            } elseif ($isDraftSave) {
                $return = redirect('reimbursement-travel/add-item/' . $id_main . '/' . $this->resolveBulkReturnDayId($request, $id_main))->with(['success' => $resolved['notif']]);
            } else {
                $return = redirect()->route('reimbursement-travel.show', $id_main)->with(['success' => $resolved['notif']]);
            }
        } else {
            if (isset($_POST['save_item'])) {
                $status = $currentStatus;
                $return = redirect('reimbursement-travel/add-days/' . $id_main);
            } else if (isset($_POST['save_owner'])) {
                $status = 3;
                $return = redirect()->back()->with(['success' => "Reimbursement Successfully Updated"]);
            } else if (isset($_POST['edit_owner'])) {
                // Owner / Finance Manager "Update": finished edit, so land on
                // the submission's detail page rather than back on the form.
                $status = $currentStatus;
                $return = redirect()->route('reimbursement-travel.show', $id_main)->with('success', 'Reimbursement Successfully Updated');
            } else if (isset($_POST['edit_finance'])) {
                // Finance / HR / HR GA / Finance Supervisor "Update": same --
                // this is the button those roles actually press (add-item.blade
                // renders #edit_finance for them, not #action_button), which is
                // why pointing only the owner's Update at the detail page left
                // approvers still stuck on the edit screen (Oct 2026 report).
                $status = ($currentStatus > 1) ? $currentStatus : 1;
                $return = redirect()->route('reimbursement-travel.show', $id_main)->with('success', 'Reimbursement Successfully Updated');
            } else if (isset($_POST['save_finance'])) {
                $status = 2;
                $return = redirect('reimbursement-travel-approval')->with(['success' => "Reimbursement Successfully Submitted"]);
            } else {
                // Default update (e.g. Update via edit_finance/edit_owner where the
                // button name did not reach $_POST): treat as an in-place update and
                // return to THIS submission's detail page, NOT the approval tab,
                // so the editor lands on what they just changed.
                // Status is left untouched so an approver's edit does not silently
                // reset it.
                $status = $currentStatus;
                $return = redirect()->route('reimbursement-travel.show', $id_main)->with(['success' => 'Reimbursement Successfully Updated']);
            }
        }

        DB::beginTransaction();
        try {
            $legs = (array) $request->input('reimburse', []);
            $firstLeg = reset($legs);
            Reimbursement::whereId($id_main)->update([
                'remark' => $request->remark,
                'reimbursement_department_id' => $request->reimbursement_department_id,
                'date' => is_array($firstLeg) ? ($firstLeg['date'] ?? $main->date) : $main->date,
            ]);

            $this->syncBulkTripRates((array) $request->input('rates', []), $id_main, (string) ($main->travel_type ?? 'Domestic'));

            $tripRateMap = TravelTripRate::where('reimbursement_id', $id_main)
                ->get()
                ->mapWithKeys(function ($row) {
                    return [strtoupper((string) $row->currency) => (float) $row->rate];
                })
                ->toArray();

            $allowIncomplete = isset($_POST['save_draft']) || isset($_POST['save_item']);
            $draftFallbackCostTypeId = (int) (TravelType::min('id') ?: 0);
            $dayInvoiceByKey = [];
            $newLegs = [];

            foreach ($legs as $key => $value) {
                if (!is_array($value)) {
                    continue;
                }
                $travelId = (int) ($value['travel_id'] ?? 0);
                $dayRow = $travelId > 0
                    ? ReimbursementTravel::where('id', $travelId)->where('reimbursement_id', $id_main)->first()
                    : null;
                if (!$dayRow) {
                    // A card without a travel_id is a day added in this same
                    // edit form ("Add New Item"): created below, after the saved
                    // days are updated. A stale id that no longer exists is skipped.
                    if ($travelId <= 0) {
                        $newLegs[$key] = $value;
                    }
                    continue;
                }

                $dayResult = $this->applyBulkTravelDayUpdate(
                    $request,
                    (int) $key,
                    $value,
                    $id_main,
                    (int) $dayRow->id,
                    $dayRow,
                    $tripRateMap,
                    $ownerUserId,
                    $allowIncomplete,
                    $draftFallbackCostTypeId,
                    $dayInvoiceByKey
                );
                $dayInvoiceByKey[(int) $key] = $dayResult['no_invoice'];
            }

            if (!empty($newLegs)) {
                $this->persistTravelDays($request, $main, $tripRateMap, $newLegs, $dayInvoiceByKey);
                $this->recomputeAllTravelDayTotalsForReimbursement($id_main);
            }

            // Every saved day above got fresh detail rows and the attachments the
            // user kept were copied onto them, so any row-level attachment still
            // pointing at a detail row that no longer exists is one the user
            // removed (or a leftover from an earlier save). Drop it: otherwise
            // TravelAttachmentResolver::repairForReimbursement() -- run each time
            // the edit page opens -- treats it as a lost file and re-attaches it,
            // so a deleted document "comes back". Only DB rows go; files on disk stay.
            if ($this->attachmentTableReady()) {
                $liveDetailIds = DB::table('reimbursement_travel_details')
                    ->where('reimbursement_id', $id_main)
                    ->pluck('id')
                    ->all();
                ReimbursementAttachment::where('reimbursement_id', $id_main)
                    ->where('detail_type', 'reimbursement_travel_details')
                    ->whereNotIn('detail_id', $liveDetailIds)
                    ->delete();
            }

            $total = DB::select(DB::raw("SELECT sum(total) as total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
            Reimbursement::where('id', $id_main)->update([
                'status' => $status,
                'nominal_pengajuan' => $this->normalizeTravelMoneyValue($total ?? ''),
            ]);

            $this->refreshTravelReimbursementReport((int) $id_main);

            $logRow = Reimbursement::find($id_main);
            ActivityLogger::log(
                'reimbursement-travel',
                $status == 9 ? 'reject' : 'update',
                $status == 9 ? 'Item reimbursement travel ditolak/diperbaharui' : 'Item reimbursement travel diperbaharui (semua hari)',
                $logRow ? $logRow->no_reimbursement : null,
                'reimbursement',
                $id_main,
                ['status' => $status]
            );

            if ((int) $request->input('id_user') == (int) $request->input('id_editor')) {
                if ($sendSubmissionNotifications && $status === 0) {
                    $this->sendTravelSubmissionNotifications((int) $id_main);
                }
            }

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withInput()->withErrors(['Error ' . $e->getMessage()]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return redirect()->back()->withInput()->withErrors(['Error ' . $e->getMessage()]);
        }

        return $this->respondAfterTravelSave($request, $return);
    }

    private function resolveBulkReturnDayId(Request $request, int $idMain): int
    {
        $legs = (array) $request->input('reimburse', []);
        foreach ($legs as $value) {
            $travelId = (int) (is_array($value) ? ($value['travel_id'] ?? 0) : 0);
            if ($travelId <= 0) {
                continue;
            }
            $exists = ReimbursementTravel::where('id', $travelId)
                ->where('reimbursement_id', $idMain)
                ->exists();
            if ($exists) {
                return $travelId;
            }
        }

        return (int) (ReimbursementTravel::where('reimbursement_id', $idMain)->min('id') ?? 0);
    }

    /**
     * Create-style nested rates (rates[i][code/rate]) synced to
     * travel_trip_rates -- mirrors syncTripRatesFromMainForm().
     */
    private function syncBulkTripRates(array $rates, int $reimbursementId, string $travelType): void
    {
        $hasPayload = false;
        foreach ($rates as $r) {
            if (!is_array($r)) {
                continue;
            }
            $currency = strtoupper(trim((string) ($r['code'] ?? '')));
            if ($currency === '') {
                continue;
            }
            $rate = $currency === 'IDR'
                ? '1.00'
                : $this->normalizeExchangeRateValue($r['rate'] ?? '');
            $hasPayload = true;
            TravelTripRate::updateOrCreate(
                ['reimbursement_id' => $reimbursementId, 'currency' => $currency],
                ['rate' => $rate]
            );
        }

        if (!$hasPayload) {
            return;
        }

        $this->ensureDefaultTripRates($reimbursementId, $travelType);
    }

    /**
     * Save one existing day inside updateAllItems(). Mirrors the day-header
     * update of updateItem() plus the day-level invoice/file handling of
     * persistTravelDays(); detail rows mirror updateItem()'s loop.
     *
     * @return array{no_invoice:string}
     */
    private function applyBulkTravelDayUpdate(Request $request, int $key, array $value, int $idMain, int $travelId, $dayRow, array $tripRateMap, int $ownerUserId, bool $allowIncomplete, int $draftFallbackCostTypeId, array $dayInvoiceByKey): array
    {
        // Partition this day's brand-new uploads exactly like a fresh
        // submission: untagged files stay day-level, tagged files belong to
        // their Expense Detail row.
        $dayUploadFiles = [];
        $rowTaggedFiles = [];
        $ocrCandidateFiles = [];
        $multiFiles = (array) $request->file('reimburse.' . $key . '.files', []);
        $rowTags = (array) ($value['file_row_tags'] ?? []);
        $fileTypes = (array) ($value['file_types'] ?? []);
        foreach ($multiFiles as $fileIdx => $uploadedFile) {
            if (!$uploadedFile instanceof UploadedFile) {
                continue;
            }
            if ($this->rememberDocType($uploadedFile, $fileTypes[$fileIdx] ?? null) !== self::DOC_TYPE_PROOF) {
                $ocrCandidateFiles[] = $uploadedFile;
            }
            $tag = trim((string) ($rowTags[$fileIdx] ?? ''));
            if ($tag === '') {
                $dayUploadFiles[] = $uploadedFile;
            } else {
                $rowTaggedFiles[$tag][] = $uploadedFile;
            }
        }

        $this->guardAgainstDuplicateEvidenceFile($ocrCandidateFiles);

        // An ALREADY-STORED file whose Invoice-vs-Proof dropdown was changed in
        // this edit. Applied to the stored row before the day's kept files get
        // copied onto their new detail rows below, so the copy (which carries
        // doc_type across) picks up the corrected value rather than the old one.
        $this->applyKeptAttachmentDocTypes($value['keep_attachment_doc_types'] ?? null, $idMain);

        $referDayRaw = $value['refer_day'] ?? '';
        $referenceInvoiceRaw = trim((string) ($value['reference_invoice'] ?? ''));
        $allowanceOnlyRaw = !empty($value['allowance_only']);
        $touchedEvidence = !empty($ocrCandidateFiles)
            || ($referDayRaw !== '' && $referDayRaw !== null)
            || $referenceInvoiceRaw !== ''
            || $allowanceOnlyRaw;

        if ($touchedEvidence) {
            $dayInvoice = $this->resolveTravelRowInvoiceNumber(
                $ocrCandidateFiles,
                $travelId,
                (string) ($value['date'] ?? ''),
                $value['total'] ?? '',
                $referenceInvoiceRaw,
                $ownerUserId,
                $idMain,
                'reimbursement_travel',
                (string) ($value['no_invoice'] ?? '')
            );
            if (empty($ocrCandidateFiles) && $referDayRaw !== '' && is_numeric($referDayRaw)
                && (int) $referDayRaw < $key && isset($dayInvoiceByKey[(int) $referDayRaw])) {
                $dayInvoice = [
                    'no_invoice' => $dayInvoiceByKey[(int) $referDayRaw],
                    'reference_reimbursement_id' => $idMain,
                ];
            }
            $zeroExpenseDay = $dayInvoice['reference_reimbursement_id'] !== null
                || ($allowanceOnlyRaw && empty($ocrCandidateFiles));
        } else {
            // Nothing evidence-related submitted for this day. Preserve a
            // previously-saved same-submission refer ("refer day") when the
            // day was clearly left untouched: no explicit refer cancel, no
            // kept/new day-level files and no non-zero expense claimed.
            // Previously the linkage was unconditionally dropped here on the
            // assumption that a kept refer always re-sends its signal -- but
            // the edit form re-derives the refer target by matching invoice
            // strings, so editing the source day's invoice orphaned every
            // untouched refer day and forced a "refer ulang" on days the
            // user never meant to change (Oct 2026 report). An explicit
            // cancel is still honoured: cancelling to claim own
            // expenses/files either takes the evidence path above or submits
            // non-zero expense rows, both of which clear the link.
            $wasSelfRefer = (int) ($dayRow->reference_reimbursement_id ?? 0) === $idMain
                && (int) ($dayRow->reference_reimbursement_id ?? 0) > 0;
            $referCancelled = !empty($value['refer_cancelled']);
            $keptDayFiles = (array) ($value['keep_day_attachment_ids'] ?? []);
            $submittedDetails = isset($value['detail']) && is_array($value['detail']) ? $value['detail'] : [];
            $hasNonZeroExpense = false;
            foreach ($submittedDetails as $detailValue) {
                if (!is_array($detailValue) || trim((string) ($detailValue['cost_type_id'] ?? '')) === '') {
                    continue;
                }
                if (abs($this->normalizeTravelAmountValue($detailValue['amount'] ?? '')) > 0.00001) {
                    $hasNonZeroExpense = true;
                    break;
                }
            }
            if ($wasSelfRefer && !$referCancelled && empty($keptDayFiles) && empty($dayUploadFiles) && empty($rowTaggedFiles) && !$hasNonZeroExpense) {
                // Refresh the stored invoice copy from the earliest
                // already-saved earlier day so a source-day invoice edit
                // doesn't leave a stale copy behind.
                $sourceInvoice = '';
                foreach ($dayInvoiceByKey as $srcInvoice) {
                    if (trim((string) $srcInvoice) !== '') {
                        $sourceInvoice = (string) $srcInvoice;
                        break;
                    }
                }
                $dayInvoice = [
                    'no_invoice' => $sourceInvoice !== '' ? $sourceInvoice : (string) ($dayRow->no_invoice ?? ''),
                    'reference_reimbursement_id' => $idMain,
                ];
                $zeroExpenseDay = true;
            } else {
                $dayInvoice = [
                    'no_invoice' => (string) ($dayRow->no_invoice ?? ''),
                    'reference_reimbursement_id' => null,
                ];
                $zeroExpenseDay = false;
            }
        }

        $tripTypeId = $this->normalizeTripTypeId($value['trip_type_id'] ?? null);
        $computedAllowance = $this->computeAllowanceInIdr((int) $tripTypeId, $idMain);

        $dayUpdate = [
            'date' => $value['date'] ?? $dayRow->date,
            'purpose' => $value['purpose'] ?? '',
            'trip_type_id' => $tripTypeId,
            'hotel_condition_id' => $this->normalizeHotelConditionId($value['hotel_condition_id'] ?? null, $tripTypeId),
            'start_time' => $this->normalizeTravelTime($value['start_time'] ?? null, $tripTypeId),
            'end_time' => $this->normalizeTravelTime($value['end_time'] ?? null, $tripTypeId),
            'allowance' => $computedAllowance !== null ? $computedAllowance : $this->normalizeTravelMoneyValue($value['allowance'] ?? ''),
            'no_invoice' => $dayInvoice['no_invoice'],
            'reference_reimbursement_id' => $dayInvoice['reference_reimbursement_id'],
            'merchant_name' => $touchedEvidence ? ($value['merchant_name'] ?? $dayRow->merchant_name) : $dayRow->merchant_name,
        ];

        // Store the user's actual choice. It used to be re-derived on load
        // ("no evidence AND some expense rows AND all amounts zero"), but
        // ticking the box clears the expense rows and rows without a cost type
        // are skipped when saving, so the day came back with no detail rows and
        // the guess failed -- the checkbox silently un-ticked itself after
        // saving a draft.
        if ($this->allowanceOnlyColumnReady()) {
            $dayUpdate['allowance_only'] = $allowanceOnlyRaw ? 1 : 0;
        }

        ReimbursementTravel::where('id', $travelId)->update($dayUpdate);

        // Drop the day-level files the user removed BEFORE appending new uploads:
        // the delete below keeps only the ids the form posted back, so running
        // it after the append wiped the just-uploaded evidence (its id is never
        // in the "kept" list).
        if ($this->attachmentTableReady()) {
            $keptDayIds = collect((array) ($value['keep_day_attachment_ids'] ?? []))
                ->map(function ($v) { return (int) $v; })
                ->filter(function ($v) { return $v > 0; })
                ->values();
            // A saved day-level file the user re-tagged to an Expense Detail row
            // (the "+" button does this on its own, see autoTagFirstUntaggedFile())
            // is posted under keep_attachment_ids[row], not keep_day_attachment_ids.
            // It must survive this delete; it is copied onto its row below and the
            // day-level original is dropped afterwards.
            $rowTaggedKeepIds = collect((array) ($value['keep_attachment_ids'] ?? []))
                ->flatten()
                ->map(function ($v) { return (int) $v; })
                ->filter(function ($v) { return $v > 0; })
                ->values();
            $protectedDayIds = $keptDayIds->merge($rowTaggedKeepIds)->unique()->values();
            ReimbursementAttachment::where('detail_type', 'reimbursement_travel')
                ->where('detail_id', $travelId)
                ->when($protectedDayIds->isNotEmpty(), function ($q) use ($protectedDayIds) {
                    $q->whereNotIn('id', $protectedDayIds->all());
                }, function ($q) use ($value) {
                    // No keep marker at all (legacy payload): keep everything.
                    if (!array_key_exists('keep_day_present', (array) $value)) {
                        $q->whereRaw('1 = 0');
                    }
                })
                ->delete();

            // A saved file the user moved from an Expense Detail row to "General"
            // (or whose row was removed) comes back in keep_day_attachment_ids but
            // is still stored against the row, so the delete above ignores it and
            // nothing re-creates it at day level: it just vanished. Copy it up.
            $this->promoteRowAttachmentsToDay($keptDayIds->all(), $idMain, $travelId);
        }

        // Any new day-level upload is kept -- also "proof" files (ticket,
        // assignment letter), which are not OCR candidates and so never set
        // $touchedEvidence.
        if (!empty($dayUploadFiles)) {
            $this->appendUploadedAttachments($idMain, 'travel', 'reimbursement_travel', $travelId, $dayUploadFiles);
        }

        $details = isset($value['detail']) && is_array($value['detail']) ? $value['detail'] : [];
        $keepRows = isset($value['keep_attachment_ids']) && is_array($value['keep_attachment_ids'])
            ? $value['keep_attachment_ids']
            : [];
        $keepPresent = isset($value['keep_attachment_present']) && is_array($value['keep_attachment_present'])
            ? $value['keep_attachment_present']
            : [];

        DB::select(DB::raw("UPDATE reimbursement_travel_details SET status=0  WHERE reimbursement_travel_id = '$travelId'"));

        $savedRowTags = [];
        foreach ($details as $j => $v) {
            if (!is_array($v)) {
                continue;
            }
            $costTypeId = trim((string) ($v['cost_type_id'] ?? ''));
            $rowFiles = $rowTaggedFiles[(string) $j] ?? [];
            if ($costTypeId === '') {
                if ($allowIncomplete && !empty($rowFiles) && $draftFallbackCostTypeId > 0) {
                    $costTypeId = (string) $draftFallbackCostTypeId;
                } else {
                    continue;
                }
            }

            $oldDetailId = 0;
            $legacyEvidence = '';
            $idDetailRaw = $v['id_detail'] ?? '';
            if ($idDetailRaw !== '' && ctype_digit((string) $idDetailRaw)) {
                $oldDetailId = (int) $idDetailRaw;
                $rowEv = DB::select(
                    'SELECT evidence FROM reimbursement_travel_details WHERE id = ? LIMIT 1',
                    [$oldDetailId]
                );
                $legacyEvidence = !empty($rowEv) ? ($rowEv[0]->evidence ?? '') : '';
            }

            $currencyCode = strtoupper(trim((string) ($v['currency'] ?? '')));
            if ($currencyCode === '') {
                $currencyCode = 'IDR';
            }

            // Same as updateItem(): always resolve (no per-row reference
            // input exists in this UI); untouched rows carry their stored
            // invoice forward, and day-level allowance-only/refer zeroing
            // flows from $zeroExpenseDay below.
            $rowInvoice = $this->resolveTravelRowInvoiceNumber(
                $rowFiles,
                $oldDetailId > 0 ? $oldDetailId : null,
                (string) ($value['date'] ?? ''),
                $v['amount'] ?? '',
                '',
                $ownerUserId,
                $idMain
            );

            $zeroExpenseRow = $zeroExpenseDay || $rowInvoice['reference_reimbursement_id'] !== null;
            $amountValue = $zeroExpenseRow ? 0.0 : $this->normalizeTravelAmountValue($v['amount'] ?? '');
            $rateValue = ($currencyCode === 'IDR') ? 1.0 : ((float) ($tripRateMap[$currencyCode] ?? 0));
            $computedIdrRate = $zeroExpenseRow ? 0.0 : $this->computeDetailIdrRate(
                $amountValue,
                $rateValue,
                $currencyCode,
                (string) ($v['payment_type'] ?? '')
            );

            $new = new ReimbursementTravelDetail;
            $new->reimbursement_id = $idMain;
            $new->reimbursement_travel_id = $travelId;
            $new->cost_type_id = (int) $costTypeId;
            $new->destination = $v['destination'] ?? '';
            $new->remarks = $v['remarks'] ?? null;
            $new->payment_type = $v['payment_type'] ?? '';
            $new->no_invoice = $rowInvoice['no_invoice'];
            $new->reference_reimbursement_id = $rowInvoice['reference_reimbursement_id'];
            $new->currency = $currencyCode;
            $new->amount = $amountValue;
            $new->idr_rate = $computedIdrRate;
            $new->tax = $zeroExpenseRow ? 0.0 : $this->normalizeTravelMoneyValue($v['tax'] ?? '0');
            $new->evidence = '';
            $new->status = 1;
            $new->save();

            $allAttachmentNames = $this->syncBulkDayRowAttachments(
                (array) ($keepRows[$j] ?? []),
                array_key_exists($j, $keepPresent) || array_key_exists($j, $keepRows),
                $rowFiles,
                $idMain,
                $oldDetailId,
                (int) $new->id,
                $legacyEvidence
            );
            $new->evidence = $allAttachmentNames[0] ?? '';
            $new->save();
            $savedRowTags[(string) $j] = true;
        }

        // A kept file tagged to a row that was not saved (the row was removed, or
        // skipped for a blank cost type) used to be dropped here and then purged
        // by the orphan cleanup in updateAllItems() -- the user's evidence just
        // vanished. Keep it at day level instead.
        $this->rescueKeptAttachmentsOfUnsavedRows($keepRows, $savedRowTags, $idMain, $travelId);

        // Day-level files that were copied onto a saved row: remove the day-level
        // original so the file is not listed twice (unless the form also kept it
        // at day level on purpose).
        if ($this->attachmentTableReady()) {
            $movedIds = [];
            foreach ($keepRows as $tag => $rawIds) {
                if (!isset($savedRowTags[(string) $tag])) {
                    continue;
                }
                foreach ((array) $rawIds as $id) {
                    if ((int) $id > 0) {
                        $movedIds[] = (int) $id;
                    }
                }
            }
            $stillDay = array_map('intval', (array) ($value['keep_day_attachment_ids'] ?? []));
            $movedIds = array_values(array_diff(array_unique($movedIds), $stillDay));
            if (!empty($movedIds)) {
                ReimbursementAttachment::where('detail_type', 'reimbursement_travel')
                    ->where('detail_id', $travelId)
                    ->whereIn('id', $movedIds)
                    ->delete();
            }
        }

        DB::select(DB::raw("DELETE FROM reimbursement_travel_details WHERE reimbursement_travel_id = '$travelId' AND status=0"));

        $this->syncTravelDayTotalAfterDetailsSave($travelId);

        return ['no_invoice' => $dayInvoice['no_invoice']];
    }

    /**
     * @param array<int, int> $keptIds ids posted as keep_day_attachment_ids
     */
    private function promoteRowAttachmentsToDay(array $keptIds, int $idMain, int $travelId): void
    {
        if (empty($keptIds)) {
            return;
        }
        $haveDay = ReimbursementAttachment::where('detail_type', 'reimbursement_travel')
            ->where('detail_id', $travelId)
            ->whereIn('id', $keptIds)
            ->pluck('id')
            ->all();
        $needed = array_values(array_diff($keptIds, $haveDay));
        if (empty($needed)) {
            return;
        }
        $dayNames = ReimbursementAttachment::where('detail_type', 'reimbursement_travel')
            ->where('detail_id', $travelId)
            ->pluck('file_name')
            ->all();
        $rows = ReimbursementAttachment::where('detail_type', 'reimbursement_travel_details')
            ->where('reimbursement_id', $idMain)
            ->whereIn('id', $needed)
            ->orderBy('id')
            ->get();
        foreach ($rows as $att) {
            if (in_array((string) $att->file_name, $dayNames, true)) {
                continue;
            }
            ReimbursementAttachment::create([
                'reimbursement_id' => $idMain,
                'module' => 'travel',
                'detail_type' => 'reimbursement_travel',
                'detail_id' => $travelId,
                'file_name' => $att->file_name,
                'original_name' => $att->original_name,
                'doc_type' => $this->normalizeDocType($att->doc_type ?? null),
                'mime_type' => $att->mime_type,
                'file_size' => (int) $att->file_size,
                'created_by' => auth()->id(),
            ]);
            $dayNames[] = (string) $att->file_name;
        }
    }

    /**
     * @param array<int|string, mixed> $keepRows   posted keep_attachment_ids[rowTag][]
     * @param array<string, bool>      $savedRowTags row indexes that produced a detail row
     */
    private function rescueKeptAttachmentsOfUnsavedRows(array $keepRows, array $savedRowTags, int $idMain, int $travelId): void
    {
        if (!$this->attachmentTableReady()) {
            return;
        }
        $ids = [];
        foreach ($keepRows as $tag => $rawIds) {
            if (isset($savedRowTags[(string) $tag])) {
                continue;
            }
            foreach ((array) $rawIds as $id) {
                if ((int) $id > 0) {
                    $ids[] = (int) $id;
                }
            }
        }
        if (empty($ids)) {
            return;
        }
        $already = ReimbursementAttachment::where('detail_type', 'reimbursement_travel')
            ->where('detail_id', $travelId)
            ->pluck('file_name')
            ->all();
        $rows = ReimbursementAttachment::where('detail_type', 'reimbursement_travel_details')
            ->where('reimbursement_id', $idMain)
            ->whereIn('id', array_unique($ids))
            ->orderBy('id')
            ->get();
        foreach ($rows as $att) {
            if (in_array((string) $att->file_name, $already, true)) {
                continue;
            }
            ReimbursementAttachment::create([
                'reimbursement_id' => $idMain,
                'module' => 'travel',
                'detail_type' => 'reimbursement_travel',
                'detail_id' => $travelId,
                'file_name' => $att->file_name,
                'original_name' => $att->original_name,
                'doc_type' => $this->normalizeDocType($att->doc_type ?? null),
                'mime_type' => $att->mime_type,
                'file_size' => (int) $att->file_size,
                'created_by' => auth()->id(),
            ]);
        }
    }

    /**
     * Day-scoped variant of syncAttachmentsFromPreviousDetail() for the bulk
     * edit payload: already-stored files are kept by explicit id (removed
     * chips simply omit theirs), brand-new row-tagged uploads are appended.
     */
    private function syncBulkDayRowAttachments(array $keepIdsRaw, bool $hasKeepField, array $uploadedFiles, int $reimbursementId, int $oldDetailId, int $newDetailId, string $legacyEvidence = ''): array
    {
        $validUploads = [];
        $seen = [];
        foreach ($uploadedFiles as $candidate) {
            if (!$candidate instanceof UploadedFile) {
                continue;
            }
            $objectId = spl_object_id($candidate);
            if (isset($seen[$objectId])) {
                continue;
            }
            $seen[$objectId] = true;
            $validUploads[] = $candidate;
        }

        if (!$this->attachmentTableReady()) {
            if (!empty($validUploads)) {
                $first = $this->storeTravelEvidenceFile($validUploads[0]);
                return $first === '' ? [] : [$first];
            }
            $legacyEvidence = trim($legacyEvidence);
            return $legacyEvidence === '' ? [] : [$legacyEvidence];
        }

        $keptFileNames = [];
        if ($hasKeepField) {
            $keepIds = collect($keepIdsRaw)
                ->map(function ($v) { return (int) $v; })
                ->filter(function ($v) { return $v > 0; })
                ->values();
            $oldAttachments = $keepIds->isEmpty()
                ? collect()
                : ReimbursementAttachment::whereIn('detail_type', ['reimbursement_travel_details', 'reimbursement_travel'])
                    ->where('reimbursement_id', $reimbursementId)
                    ->whereIn('id', $keepIds->all())
                    ->orderBy('id')
                    ->get();
        } elseif ($oldDetailId > 0) {
            $oldAttachments = ReimbursementAttachment::where('detail_type', 'reimbursement_travel_details')
                ->where('detail_id', $oldDetailId)
                ->orderBy('id')
                ->get();
        } else {
            $oldAttachments = collect();
        }

        if ($oldDetailId > 0) {
            $this->ensureLegacyAttachmentMigrated($reimbursementId, 'travel', 'reimbursement_travel_details', $oldDetailId, $legacyEvidence);
        }

        if ($oldAttachments->isNotEmpty()) {
            foreach ($oldAttachments as $attachment) {
                ReimbursementAttachment::create([
                    'reimbursement_id' => $reimbursementId,
                    'module' => 'travel',
                    'detail_type' => 'reimbursement_travel_details',
                    'detail_id' => $newDetailId,
                    'file_name' => $attachment->file_name,
                    'original_name' => $attachment->original_name,
                    // See syncAttachmentsFromPreviousDetail(): the stored
                    // Invoice-vs-Proof choice must survive a re-save.
                    'doc_type' => $this->normalizeDocType($attachment->doc_type ?? null),
                    'mime_type' => $attachment->mime_type,
                    'file_size' => (int) $attachment->file_size,
                    'created_by' => auth()->id(),
                ]);
                $keptFileNames[] = (string) $attachment->file_name;
            }
        }

        $newFiles = $this->appendUploadedAttachments(
            $reimbursementId,
            'travel',
            'reimbursement_travel_details',
            $newDetailId,
            $validUploads
        );

        return array_values(array_filter(array_merge($keptFileNames, $newFiles)));
    }

    /**
     * Legacy per-day save: a row skipped for a blank cost type is not recreated,
     * so its stored files used to become orphans (then re-attached by guesswork
     * or lost). Keep them at day level instead.
     */
    private function keepAttachmentsOfSkippedRow(Request $request, int $rowIndex, int $idMain, int $travelId): void
    {
        if (!$this->attachmentTableReady()) {
            return;
        }
        $q = ReimbursementAttachment::where('reimbursement_id', $idMain)
            ->where('detail_type', 'reimbursement_travel_details');
        $keep = collect((array) data_get($request->input('keep_attachment_ids', []), $rowIndex, []))
            ->map(function ($v) { return (int) $v; })
            ->filter(function ($v) { return $v > 0; })
            ->all();
        $oldId = $request->id_detail[$rowIndex] ?? '';
        if (!empty($keep)) {
            $q->whereIn('id', $keep);
        } elseif ($oldId !== '' && ctype_digit((string) $oldId)) {
            $q->where('detail_id', (int) $oldId);
        } else {
            return;
        }
        $already = ReimbursementAttachment::where('detail_type', 'reimbursement_travel')
            ->where('detail_id', $travelId)->pluck('file_name')->all();
        foreach ($q->orderBy('id')->get() as $att) {
            if (in_array((string) $att->file_name, $already, true)) {
                continue;
            }
            ReimbursementAttachment::create([
                'reimbursement_id' => $idMain,
                'module' => 'travel',
                'detail_type' => 'reimbursement_travel',
                'detail_id' => $travelId,
                'file_name' => $att->file_name,
                'original_name' => $att->original_name,
                'doc_type' => $this->normalizeDocType($att->doc_type ?? null),
                'mime_type' => $att->mime_type,
                'file_size' => (int) $att->file_size,
                'created_by' => auth()->id(),
            ]);
            $already[] = (string) $att->file_name;
        }
    }

    /**
     * Submission totals + BDC/Cash report for the bulk edit save -- same
     * numbers updateItem() writes after saving one day.
     */
    private function refreshTravelReimbursementReport(int $idMain): void
    {
        $allowance = DB::select(DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$idMain'"))['0']->total;

        $sum = function (string $payment, $costTypeId = null, string $column = 'idr_rate') use ($idMain) {
            $sql = "SELECT sum($column) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$idMain' AND payment_type='$payment'";
            if ($costTypeId !== null) {
                $sql .= " AND cost_type_id = " . (int) $costTypeId;
            }
            return DB::select(DB::raw($sql))['0']->total;
        };

        Reimbursement::whereId($idMain)->update([
            'total_bdc' => $sum('BDC') ?? 0,
            'allowance_bdc' => 0,
            'simcard_bdc' => $sum('BDC', 8) ?? 0,
            'flight_bdc' => $sum('BDC', 4) ?? 0,
            'rentalcar_bdc' => $sum('BDC', 3) ?? 0,
            'hotel_bdc' => $sum('BDC', 1) ?? 0,
            'toll_bdc' => $sum('BDC', 5) ?? 0,
            'gasoline_bdc' => $sum('BDC', 7) ?? 0,
            'taxi_bdc' => $sum('BDC', 2) ?? 0,
            'train_bdc' => $sum('BDC', 6) ?? 0,
            'tax_bdc' => $sum('BDC', null, 'tax') ?? 0,
            'others_bdc' => $sum('BDC', 9) ?? 0,
            'total_cash' => $sum('Cash') ?? 0,
            'allowance_cash' => $allowance,
            'simcard_cash' => $sum('Cash', 8) ?? 0,
            'flight_cash' => $sum('Cash', 4) ?? 0,
            'rentalcar_cash' => $sum('Cash', 3) ?? 0,
            'hotel_cash' => $sum('Cash', 1) ?? 0,
            'toll_cash' => $sum('Cash', 5) ?? 0,
            'gasoline_cash' => $sum('Cash', 7) ?? 0,
            'taxi_cash' => $sum('Cash', 2) ?? 0,
            'train_cash' => $sum('Cash', 6) ?? 0,
            'tax_cash' => $sum('Cash', null, 'tax') ?? 0,
            'others_cash' => $sum('Cash', 9) ?? 0,
        ]);
    }

    /**
     * Submission notifications for the bulk edit save -- same messages
     * updateItem() sends when the owner's own edit re-submits (status 0).
     */
    private function sendTravelSubmissionNotifications(int $idMain): void
    {
        $data = Reimbursement::find($idMain);
        if (!$data) {
            return;
        }
        $user = \App\User::where('id', $data->id_user)->first();
        if (!$user) {
            return;
        }

        \Curl::to('https://api.fonnte.com/send')
            ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
            ->withData([
                'target' => FonnteMessenger::normalizePhone($user->phoneNumber),
                'message' =>
                    "Hai *" .
                    $user->name .
                    "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                    $data->no_reimbursement .
                    "* sebesar *Rp " .
                    number_format($data->nominal_pengajuan, 0, ',', '.') .
                    "* telah diajukan.\n\nSaat ini sedang menunggu Proses Verifikasi oleh Head Department.\n\nTerima kasih.
                    \n\nKlik untuk melihat detail pengajuan : " .
                    url('/reimbursement-travel/' . $data->id),
            ])->post();

        $id_approval = $user->id_approval;
        $approval = DB::select(DB::raw("SELECT * FROM users WHERE id='$id_approval'"));

        if (!empty($approval)) {
            \Curl::to('https://api.fonnte.com/send')
                ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                ->withData([
                    'target' => FonnteMessenger::normalizePhone($approval[0]->phoneNumber),
                    'message' =>
                        "Hai *" .
                        $approval[0]->name .
                        "* dengan nomor *" .
                        $data->no_reimbursement .
                        "* sebesar *Rp " .
                        number_format($data->nominal_pengajuan, 0, ',', '.') .
                        "* telah diajukan kembali.\n\nSaat ini sedang menunggu Proses *Verifikasi Anda*.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
                        url('/reimbursement-travel/' . $data->id),
                ])->post();
        }
    }

    public function addNewItem(Request $request, $id_main)
    {
        $data  = DB::select( DB::raw("SELECT * FROM reimbursement WHERE id='$id_main'"));
        if (empty($data)) {
            return redirect()->route('reimbursement-travel.index')->withErrors(['Data reimbursement tidak ditemukan.']);
        }
        if (!$this->travelEditAuthorized($data['0'])) {
            return redirect()->route('reimbursement-travel.show', $id_main);
        }

        $travel_type = $data['0']->travel_type;
        if ($travel_type == 'Domestic') {
            $tripTypes = TravelTripType::where('type','LOCAL')->get();
            $file = "add-new-item";
        } else {
            $tripTypes = TravelTripType::where('type','INTERNATIONAL')->where('is_show', 1)->get();
            $file = "add-new-item-overseas";
        }
        $types = TravelType::get();
        $hotelCondition = TravelHotelCondition::get();
        
        
        $itemQuery = DB::table('reimbursement_travel')->where('reimbursement_id', $id_main);
        $itemQuery->orderBy('id', 'asc');
        $item = $itemQuery->get()->toArray();
        $id_reimb = $data['0']->id;
        $dataTravelQuery = DB::table('reimbursement_travel')->where('reimbursement_id', $id_main);
        $dataTravelQuery->orderBy('id', 'asc');
        $data_travel = $dataTravelQuery->get()->toArray();

        // Saat user menekan tombol "Add New Item" kita kirim flag ?new=1 sehingga
        // form kosong "new item" benar-benar ditampilkan. Tanpa flag ini,
        // pembukaan ulang halaman edit akan diarahkan ke item terakhir agar user
        // tidak selalu masuk ke layar "new add item" saat membuka edit kembali.
        $forceNew = $request->query('new') === '1';
        if (!$forceNew && !empty($data_travel)) {
            $activeTravelId = (int) ($data_travel[count($data_travel) - 1]->id ?? 0);
            if ($activeTravelId > 0) {
                return redirect('reimbursement-travel/add-item/'.$id_main.'/'.$activeTravelId);
            }
        }

        $this->ensureDefaultTripRates((int) $id_main, (string) $travel_type);

        $travel_trip  = DB::select( DB::raw("SELECT * FROM travel_trip_rates WHERE reimbursement_id='$id_main'"));
        $id_detail = !empty($data_travel) ? $data_travel[0]->id : 0;
        $travel_detail = $id_detail > 0
            ? DB::select(DB::raw("SELECT * FROM reimbursement_travel_details WHERE reimbursement_travel_id='$id_detail' AND status='1' ORDER BY id ASC"))
            : [];
        $currency  = DB::select( DB::raw("SELECT * FROM travel_trip_rates WHERE reimbursement_id='$id_reimb'"));

        if (!empty($data_travel)) {
            foreach ($data_travel as $travelRow) {
                $this->repairCorruptTravelAllowance($travelRow, (int) $id_main);
            }
        }

        $payload = [
            "trip_types" => $tripTypes,
            "types" => $types,
            "hotel_conditions" => $hotelCondition,
            "not_stay_hotel_condition_id" => $this->resolveNotStayHotelConditionId(),
            "data" => $data,
            "data_travel" => $data_travel,
            "travel_trip" => $travel_trip,
            "travel_detail" => $travel_detail,
            "currency" => $currency,
            "data_item" => $item,
            "travel_type" => $travel_type,
            "is_overseas" => ($travel_type !== 'Domestic'),
            "travelEntertainmentOcrEnabled" => \App\AppSetting::isTravelOcrCheckEnabled(),
        ];

        if ($request->query('rt_partial') === '1' || $request->header('X-RT-Partial') === '1') {
            return response()->view('reimbursement-travel.partials.travel-item-pane', $payload);
        }

        return view('reimbursement-travel.'.$file.'', $payload);
    }

    private function recalculateTravelSummary($id_main)
    {
        // Allowance per tab sudah disimpan dalam IDR (sudah dikali kurs di form).
        $allowance = (float) ReimbursementTravel::where('reimbursement_id', $id_main)->sum('allowance');

        $totalBdc = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'BDC')->sum('idr_rate');
        $simcardBdc = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'BDC')->where('cost_type_id', 8)->sum('idr_rate');
        $flightBdc = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'BDC')->where('cost_type_id', 4)->sum('idr_rate');
        $rentalcarBdc = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'BDC')->where('cost_type_id', 3)->sum('idr_rate');
        $hotelBdc = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'BDC')->where('cost_type_id', 1)->sum('idr_rate');
        $tollBdc = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'BDC')->where('cost_type_id', 5)->sum('idr_rate');
        $gasolineBdc = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'BDC')->where('cost_type_id', 7)->sum('idr_rate');
        $taxiBdc = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'BDC')->where('cost_type_id', 2)->sum('idr_rate');
        $trainBdc = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'BDC')->where('cost_type_id', 6)->sum('idr_rate');
        $taxBdc = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'BDC')->sum('tax');
        $othersBdc = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'BDC')->where('cost_type_id', 9)->sum('idr_rate');

        $totalCash = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'Cash')->sum('idr_rate');
        $simcardCash = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'Cash')->where('cost_type_id', 8)->sum('idr_rate');
        $flightCash = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'Cash')->where('cost_type_id', 4)->sum('idr_rate');
        $rentalcarCash = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'Cash')->where('cost_type_id', 3)->sum('idr_rate');
        $hotelCash = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'Cash')->where('cost_type_id', 1)->sum('idr_rate');
        $tollCash = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'Cash')->where('cost_type_id', 5)->sum('idr_rate');
        $gasolineCash = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'Cash')->where('cost_type_id', 7)->sum('idr_rate');
        $taxiCash = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'Cash')->where('cost_type_id', 2)->sum('idr_rate');
        $trainCash = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'Cash')->where('cost_type_id', 6)->sum('idr_rate');
        $taxCash = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'Cash')->sum('tax');
        $othersCash = (float) ReimbursementTravelDetail::where('reimbursement_id', $id_main)->where('payment_type', 'Cash')->where('cost_type_id', 9)->sum('idr_rate');
        $nominalPengajuan = (float) ReimbursementTravel::where('reimbursement_id', $id_main)->sum('total');

        Reimbursement::whereId($id_main)->update([
            'total_bdc' => $totalBdc,
            'allowance_bdc' => 0,
            'simcard_bdc' => $simcardBdc,
            'flight_bdc' => $flightBdc,
            'rentalcar_bdc' => $rentalcarBdc,
            'hotel_bdc' => $hotelBdc,
            'toll_bdc' => $tollBdc,
            'gasoline_bdc' => $gasolineBdc,
            'taxi_bdc' => $taxiBdc,
            'train_bdc' => $trainBdc,
            'tax_bdc' => $taxBdc,
            'others_bdc' => $othersBdc,
            'total_cash' => $totalCash,
            'allowance_cash' => $allowance,
            'simcard_cash' => $simcardCash,
            'flight_cash' => $flightCash,
            'rentalcar_cash' => $rentalcarCash,
            'hotel_cash' => $hotelCash,
            'toll_cash' => $tollCash,
            'gasoline_cash' => $gasolineCash,
            'taxi_cash' => $taxiCash,
            'train_cash' => $trainCash,
            'tax_cash' => $taxCash,
            'others_cash' => $othersCash,
            'nominal_pengajuan' => $nominalPengajuan,
        ]);
    }

    public function deleteItem($id_main, $id_travel)
    {
        DB::beginTransaction();

        try {
            $reimbursement = Reimbursement::findOrFail($id_main);

            if (!$this->canManageTravelTabs($reimbursement)) {
                DB::rollback();
                return redirect()->back()->withErrors(['Anda tidak memiliki akses untuk menghapus tab ini pada status pengajuan saat ini']);
            }

            $travel = ReimbursementTravel::where('id', $id_travel)->where('reimbursement_id', $id_main)->first();
            if (!$travel) {
                DB::rollback();

                return redirect()->back()->withErrors([
                    'Tab travel tidak ditemukan. Kemungkinan sudah dihapus atau data tab di browser sudah usang — muat ulang halaman lalu coba lagi.',
                ]);
            }

            $details = ReimbursementTravelDetail::where('reimbursement_travel_id', $travel->id)->get();
            foreach ($details as $detail) {
                if (!empty($detail->evidence)) {
                    $filePath = public_path('images/file_bukti/' . $detail->evidence);
                    if (file_exists($filePath)) {
                        @unlink($filePath);
                    }
                }
            }

            ReimbursementTravelDetail::where('reimbursement_travel_id', $travel->id)->delete();
            $travel->delete();

            $remainingTravelCount = ReimbursementTravel::where('reimbursement_id', $id_main)->count();

            if ($remainingTravelCount === 0) {
                TravelTripRate::where('reimbursement_id', $id_main)->delete();
                $reimbursement->delete();
                DB::commit();

                return redirect()->route('reimbursement-travel.index')->with(['success' => 'Tab travel berhasil dihapus']);
            }

            $this->recalculateTravelSummary($id_main);
            $nextTravelId = ReimbursementTravel::where('reimbursement_id', $id_main)->orderBy('id')->value('id');

            DB::commit();

            return redirect('reimbursement-travel/add-item/' . $id_main . '/' . $nextTravelId)->with(['success' => 'Tab travel berhasil dihapus']);
        } catch (\Exception $e) {
            DB::rollback();
            return redirect()->back()->withErrors(['Error ' . $e->getMessage()]);
        } catch (\Throwable $e) {
            DB::rollback();
            return redirect()->back()->withErrors(['Error ' . $e->getMessage()]);
        }
    }

    /**
     * Same rules as the "Edit" buttons in resources/views/reimbursement-travel/detail.blade.php:
     * the submitter edits only Draft/Rejected; a Pending (or in-approval) claim is
     * editable only by the approver whose turn it is. Everyone else gets the detail page.
     */
    private function travelEditAuthorized($data): bool
    {
        if (!$data || (int) $data->reimbursement_type !== 2) {
            return false;
        }

        $user = auth()->user();
        $jabatan = (string) $user->jabatan;
        $status = (int) $data->status;
        $isSubmitter = (int) $user->id === (int) $data->id_user;
        $isSuperadmin = in_array($jabatan, ['superadmin', 'admin'], true);

        if (in_array($status, [9, 10], true)) {
            return $isSubmitter || ($status === 9 && $isSuperadmin);
        }
        if ($isSubmitter && !$isSuperadmin) {
            return false;
        }
        if ($isSuperadmin && in_array($status, [0, 1, 2, 11], true)) {
            return true;
        }
        if ($status === 0) {
            return $jabatan === 'Direktur Operasional' && $user->isHeadDeptApproverForSubmitter((int) $data->id_user);
        }
        if ($status === 1) {
            return in_array($jabatan, ['Finance', 'HR', 'HR GA', 'Finance Supervisor'], true);
        }
        if ($status === 2) {
            return in_array($jabatan, ['Finance Supervisor', 'Owner'], true);
        }
        if ($status === 11) {
            return in_array($jabatan, ['Finance Manager', 'Owner'], true);
        }

        return false;
    }

    public function edit($id)
    {
        // Route edit lama sekarang diseragamkan ke UI tab add-item (new flow).
        $reimbursement = Reimbursement::find($id);
        if (!$reimbursement) {
            return redirect()->route('reimbursement-travel.index')->withErrors(['Data reimbursement tidak ditemukan.']);
        }
        if (!$this->travelEditAuthorized($reimbursement)) {
            return redirect()->route('reimbursement-travel.show', $id);
        }

        return redirect('reimbursement-travel/add-item/' . $id);
    }

    public function editInquiry($id)
    {
        // Endpoint legacy dipertahankan untuk kompatibilitas URL lama,
        // namun diarahkan ke UI tab add-item yang baru.
        return redirect('reimbursement-travel/add-item/' . $id);
    }
    
    public function editOverseas($id)
    {
        // Endpoint legacy dipertahankan untuk kompatibilitas URL lama,
        // namun diarahkan ke UI tab add-item yang baru.
        return redirect('reimbursement-travel/add-item/' . $id);
    }

    
    public function updateInquiry(Request $request, $id)
    {
        $request->validate([
            'currency_rate' => 'required|array|min:1',
            'rate' => 'required|array|min:1',
            'currency_rate.*' => 'required|string|max:32',
            'rate.*' => 'required|string|max:80',
        ], [
            'currency_rate.required' => 'Minimal satu baris kurs (currency rate) wajib diisi.',
            'rate.required' => 'Nilai kurs wajib diisi.',
        ]);

        $this->validateTravelReimbursementItemRequest($request, false);

        // No standalone date-only block here -- a duplicate is only flagged
        // when tanggal + No Invoice + Nominal ALL match an existing claim
        // (business decision, Sep 2026), enforced per row by
        // guardAgainstDuplicateRowInvoice().
        $remark = $request->remark;
        $reimbursement_department_id = $request->reimbursement_department_id;

        //Update table reimbursement

        $form_data = array(
            'remark'        =>  $request->remark,
            'reimbursement_department_id'        =>  $request->reimbursement_department_id,
            'date'        =>  $request->date,
        );

        Reimbursement::whereId($id)->update($form_data);

        //Update table travel_trip_rates

        $count = count($request->currency_rate);
        
        $delete  = DB::select( DB::raw("DELETE FROM travel_trip_rates WHERE reimbursement_id = '$id'"));
        
        for ($i=0; $i < $count; $i++) {
          $new = new TravelTripRate;
          $new->reimbursement_id = $id;
          $new->currency = $request->currency_rate[$i];
                    $new->rate = $this->normalizeExchangeRateValue($request->rate[$i] ?? '');
          $new->save();
        }
        
        //Update table  reimbursement_travel

        $id_detail  = DB::select( DB::raw("SELECT id FROM reimbursement_travel WHERE reimbursement_id = '$id'"))['0']->id;
        $ownerUserId = (int) (Reimbursement::whereId($id)->value('id_user') ?? 0);

        $form_data = array(
            'purpose'        =>  $request->remark,
            'trip_type_id'        =>  $this->normalizeTripTypeId($request->trip_type_id),
            'hotel_condition_id'        =>  $this->normalizeHotelConditionId($request->hotel_condition_id, $request->trip_type_id),
            'start_time'        =>  $this->normalizeTravelTime($request->start_time, $request->trip_type_id),
            'end_time'        =>  $this->normalizeTravelTime($request->end_time, $request->trip_type_id),
            'allowance'        =>  $this->resolveTravelAllowanceForSave($request, (int) $id),
        );

        // Evidence/No. Invoice is captured ONCE per day (Step 1: Upload
        // Evidence), not per expense-line row -- see store() and
        // ReimbursementDuplicateGuard::findSameDayMessRelation(). The day
        // row is updated in place (same id across saves), so "keep the
        // existing evidence" when nothing new is uploaded/typed just means
        // leaving no_invoice/reference_reimbursement_id/merchant_name and the
        // existing ReimbursementAttachment rows (still tied to this same
        // $id_detail) untouched -- no copy-forward needed like the old
        // per-row recreate-every-save pattern required.
        $dayUploadFiles = [];
        $dayProofFile = $request->file('day_proof');
        if ($dayProofFile instanceof UploadedFile) {
            $dayUploadFiles[] = $dayProofFile;
        }
        $dayMainFile = $request->file('day_file');
        if ($dayMainFile instanceof UploadedFile) {
            $dayUploadFiles[] = $dayMainFile;
        }
        $dayReferenceInvoiceRaw = trim((string) $request->input('day_reference_invoice', ''));

        $existingReferenceId = (int) (DB::table('reimbursement_travel')->where('id', $id_detail)->value('reference_reimbursement_id') ?? 0);
        $dayInvoice = ['no_invoice' => '', 'reference_reimbursement_id' => $existingReferenceId > 0 ? $existingReferenceId : null];

        if (!empty($dayUploadFiles) || $dayReferenceInvoiceRaw !== '') {
            $this->guardAgainstDuplicateEvidenceFile($dayUploadFiles);
            $dayInvoice = $this->resolveTravelRowInvoiceNumber(
                $dayUploadFiles,
                (int) $id_detail,
                (string) $request->date,
                DB::table('reimbursement_travel')->where('id', $id_detail)->value('total') ?? '',
                $dayReferenceInvoiceRaw,
                $ownerUserId,
                (int) $id,
                'reimbursement_travel'
            );
            $form_data['no_invoice'] = $dayInvoice['no_invoice'];
            $form_data['reference_reimbursement_id'] = $dayInvoice['reference_reimbursement_id'];
            $form_data['merchant_name'] = $request->input('merchant_name');

            if (!empty($dayUploadFiles)) {
                $this->appendUploadedAttachments(
                    (int) $id,
                    'travel',
                    'reimbursement_travel',
                    (int) $id_detail,
                    $dayUploadFiles
                );
            }
        } elseif ($request->filled('merchant_name')) {
            $form_data['merchant_name'] = $request->input('merchant_name');
        }

        ReimbursementTravel::where('reimbursement_id', $id)->update($form_data);

        //Update table  reimbursement_travel_details

        $currencies = is_array($request->currency) ? $request->currency : [];
        $count_ = count($currencies);

        DB::select( DB::raw("UPDATE reimbursement_travel_details SET status=0  WHERE reimbursement_travel_id = '$id_detail'"));

        for ($i=0; $i < $count_; $i++) {
            $costTypeId = isset($request->cost_type_id[$i]) ? trim((string) $request->cost_type_id[$i]) : '';
            if ($costTypeId === '') {
                continue;
            }

            // A day resolved via reference-invoice (no own evidence upload)
            // has nothing of its own to expense -- it's Allowance-only, same
            // intent as the old per-row zeroExpenseForReferencedRow().
            $isReferencedDay = $dayInvoice['reference_reimbursement_id'] !== null;

            $new = new ReimbursementTravelDetail;
            $new->reimbursement_id = $id;
            $new->reimbursement_travel_id = $id_detail;
            $new->cost_type_id = (int) $costTypeId;
            $new->destination = $request->destination[$i] ?? '';
            $new->remarks = $request->remarks[$i] ?? null;
            $new->payment_type = $request->payment_type[$i] ?? '';
            $new->currency = $request->currency[$i] ?? '';
            $new->idr_rate = $isReferencedDay ? 0 : $this->normalizeTravelMoneyValue($request->idr_rate[$i] ?? '');
            $new->amount = $isReferencedDay ? 0 : $this->normalizeTravelAmountValue($request->amount[$i] ?? '');
            $new->tax = $isReferencedDay ? 0 : $this->normalizeTravelMoneyValue($request->tax[$i] ?? '0');
            // NOT NULL, no default -- evidence now lives at day level (ReimbursementAttachment
            // against the reimbursement_travel row), this column is intentionally left blank.
            $new->evidence = '';
            $new->status = 1;
            $new->save();
        }

        $delete  = DB::select( DB::raw("DELETE FROM reimbursement_travel_details WHERE reimbursement_travel_id = '$id_detail' AND status=0"));

        $this->syncTravelDayTotalAfterDetailsSave((int) $id_detail);

        $total  = DB::select( DB::raw("SELECT sum(total) as total FROM reimbursement_travel WHERE reimbursement_id='$id'"))['0']->total;

        $form_data = array(
            'status'        =>  0,
            'nominal_pengajuan' =>  $this->normalizeTravelMoneyValue($total ?? ''),
        );

        Reimbursement::where('id', $id)->update($form_data);


        $id_max = DB::select( DB::raw("SELECT max(id) as id_max FROM reimbursement_travel WHERE reimbursement_id='$id'"))['0']->id_max;
        $travel_type = DB::select( DB::raw("SELECT travel_type FROM reimbursement WHERE id='$id'"))['0']->travel_type;

        if ($travel_type=='Domestic') {
            $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id'"))['0']->total;
        } else {
            // $allowance_ = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
            // $rate = DB::select( DB::raw("SELECT rate FROM travel_trip_rates WHERE reimbursement_id='$id' AND currency='USD'"))['0']->rate;
            // $allowance = $allowance_ * $rate; 
            $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id'"))['0']->total;
        }

        $total_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='BDC'"))['0']->total;
        $allowance_bdc = 0;
        $simcard_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='BDC' AND cost_type_id = 8"))['0']->total;
        $flight_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='BDC' AND cost_type_id = 4"))['0']->total;
        $rentalcar_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='BDC' AND cost_type_id = 3"))['0']->total;
        $hotel_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='BDC' AND cost_type_id = 1"))['0']->total;
        $toll_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='BDC' AND cost_type_id = 5"))['0']->total;
        $gasoline_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='BDC' AND cost_type_id = 7"))['0']->total;
        $taxi_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='BDC' AND cost_type_id = 2"))['0']->total;
        $train_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='BDC' AND cost_type_id = 6"))['0']->total;
        $tax_bdc  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='BDC'"))['0']->total;
        $others_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='BDC' AND cost_type_id = 9"))['0']->total;

        $total_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='Cash'"))['0']->total;
        $allowance_cash = $allowance;
        $simcard_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='Cash' AND cost_type_id = 8"))['0']->total;
        $flight_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='Cash' AND cost_type_id = 4"))['0']->total;
        $rentalcar_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='Cash' AND cost_type_id = 3"))['0']->total;
        $hotel_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='Cash' AND cost_type_id = 1"))['0']->total;
        $toll_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='Cash' AND cost_type_id = 5"))['0']->total;
        $gasoline_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='Cash' AND cost_type_id = 7"))['0']->total;
        $taxi_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='Cash' AND cost_type_id = 2"))['0']->total;
        $train_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='Cash' AND cost_type_id = 6"))['0']->total;
        $tax_cash  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='Cash'"))['0']->total;
        $others_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id' AND payment_type='Cash' AND cost_type_id = 9"))['0']->total;

        $form_report = array(
            'total_bdc'        =>  $total_bdc ?? 0,
            'allowance_bdc'        =>  $allowance_bdc,
            'simcard_bdc'        =>  $simcard_bdc ?? 0,
            'flight_bdc'        =>  $flight_bdc ?? 0,
            'rentalcar_bdc'        =>  $rentalcar_bdc ?? 0,
            'hotel_bdc'        =>  $hotel_bdc ?? 0,
            'toll_bdc'        =>  $toll_bdc ?? 0,
            'gasoline_bdc'        =>  $gasoline_bdc ?? 0,
            'taxi_bdc'        =>  $taxi_bdc ?? 0,
            'train_bdc'        =>  $train_bdc ?? 0,
            'tax_bdc'        =>  $tax_bdc ?? 0,
            'others_bdc'        =>  $others_bdc ?? 0,
            'total_cash'        =>  $total_cash ?? 0,
            'allowance_cash'        =>  $allowance_cash,
            'simcard_cash'        =>  $simcard_cash ?? 0,
            'flight_cash'        =>  $flight_cash ?? 0,
            'rentalcar_cash'        =>  $rentalcar_cash ?? 0,
            'hotel_cash'        =>  $hotel_cash ?? 0,
            'toll_cash'        =>  $toll_cash ?? 0,
            'gasoline_cash'        =>  $gasoline_cash ?? 0,
            'taxi_cash'        =>  $taxi_cash ?? 0,
            'train_cash'        =>  $train_cash ?? 0,
            'tax_cash'        =>  $tax_cash ?? 0,
            'others_cash'        =>  $others_cash ?? 0,
        ); 
    
        Reimbursement::whereId($id)->update($form_report);

        $data = Reimbursement::find($id);
        $user = \App\User::where('id', $data->id_user)->first();
        $curl = \Curl::to('https://api.fonnte.com/send')
            ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
            ->withData([
                'target' => FonnteMessenger::normalizePhone($user->phoneNumber),
                'message' =>
                    "Hai *" .
                    $user->name .
                    "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                    $data->no_reimbursement .
                    "* sebesar *Rp " .
                    number_format($data->nominal_pengajuan, 0, ',', '.') .
                    "* telah diajukan kembali.\n\nSaat ini sedang menunggu Proses Verifikasi oleh Head Department.\n\nTerima kasih.
                    \n\nKlik untuk melihat detail pengajuan : " .
                    url('/reimbursement-travel/' . $data->id),
            ])->post();

        $dirops = \App\User::where('jabatan', 'Direktur Operasional')->where(function ($query) use ($user) {
                $query->where('departmentId', $user->departmentId)->orWhere('departmentId', null);
                })->get();

        $id_approval  = $user->id_approval;
        $approval = DB::select(DB::raw("SELECT * FROM users WHERE id='$id_approval'"));

        if (!empty($approval)) {
            $curl = \Curl::to('https://api.fonnte.com/send')
                ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                ->withData([
                    'target' => FonnteMessenger::normalizePhone($approval[0]->phoneNumber),
                    'message' =>
                        "Hai *" .
                        $approval[0]->name .
                        "*,\n\nPengajuan reimbursement nama *".$user->name."*  dengan nomor *" .
                        $data->no_reimbursement .
                        "* sebesar *Rp " .
                        number_format($data->nominal_pengajuan, 0, ',', '.') .
                        "* telah diajukan kembali.\n\nSaat ini sedang menunggu Proses *Verifikasi Anda*.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
                        url('/reimbursement-travel/' . $data->id),
                ])->post();
        }
        
        return redirect('reimbursement-travel')->with(['success' => 'Reimbursement Berhasil Diajukan Kembali']);
    }

    public function updateItem(Request $request, $id_main, $id_travel)
    {
        $id_travel = $this->resolveActiveTravelId($request, (int) $id_main, (int) $id_travel);
        $currentStatus = (int) (Reimbursement::whereId($id_main)->value('status') ?? 0);
        $sendSubmissionNotifications = false;

        if($request->id_user == $request->id_editor) {
            $actions = $this->applyTravelFormActionFallback($currentStatus, $this->parseTravelFormActions());
            $resolved = $this->resolveTravelItemSaveStatus($currentStatus, $actions);
            $status = $resolved['status'];
            $sendSubmissionNotifications = $resolved['sendSubmissionNotifications'];

            if ($resolved['notif'] === 'redirect') {
                $return = redirect('reimbursement-travel/add-item/'.$id_main.'?new=1');
            } elseif ($status === 0 && $sendSubmissionNotifications) {
                $return = redirect('reimbursement-travel')->with(['success' => $resolved['notif']]);
            } else {
                $return = redirect()->back()->with(['success' => $resolved['notif']]);
            }
        } else {
            if (isset($_POST['save_item'])) {
                $status = $currentStatus;
                $return = redirect('reimbursement-travel/add-item/'.$id_main.'?new=1');
            } else
          
			if (isset($_POST['save_owner'])) {
                $status = 3;
                $return = redirect()->back()->with(['success' => "Reimbursement Successfully Updated"]);
            } else if (isset($_POST['edit_owner'])) {
                $status = $currentStatus;
                $return =  redirect()->to('reimbursement-travel/add-item/'.$id_main.'/'.$id_travel.'')->with('success', 'Reimbursement Successfully Updated');
                //$return = redirect('reimbursement-travel-approval')->with(['success' => "Reimbursement Successfully Submitted"]);
            } else if (isset($_POST['edit_finance'])) {
                $status = ($currentStatus > 1) ? $currentStatus : 1;
                $return =  redirect()->to('reimbursement-travel/add-item/'.$id_main.'/'.$id_travel.'')->with('success', 'Reimbursement Successfully Updated');
                //$return = redirect()->back()->with(['success' => "Reimbursement Successfully Updated"]);
            } else if (isset($_POST['save_finance'])) {
                $status = 2;
                $return = redirect('reimbursement-travel-approval')->with(['success' => "Reimbursement Successfully Submitted"]);
            } else {
                // Default update (button name did not reach $_POST): treat as an
                // in-place update and return to the reimbursement-travel list, NOT
                // the approval tab.
                $status = $currentStatus;
                $return = redirect('reimbursement-travel')->with(['success' => 'Reimbursement Successfully Updated']);
            }


        }

        $this->validateTravelReimbursementItemRequest($request, $this->travelItemAllowIncompleteForm());

        $remark = $request->remark;
        $reimbursement_department_id = $request->reimbursement_department_id;

        //Update table reimbursement

        $form_data = array(
            'remark'        =>  $request->remark,
            'reimbursement_department_id'        =>  $request->reimbursement_department_id,
            'date'        =>  $request->date,
        );

        Reimbursement::whereId($id_main)->update($form_data);

        $this->syncTripRatesFromMainForm($request, (int) $id_main);

        $tripRateMap = TravelTripRate::where('reimbursement_id', $id_main)
            ->get()
            ->mapWithKeys(function ($row) {
                return [strtoupper((string) $row->currency) => (float) $row->rate];
            })
            ->toArray();

        //Update table  reimbursement_travel

        $form_data = array(
            'date'        =>  $request->date,
            'purpose'        =>  $request->purpose,
            'trip_type_id'        =>  $this->normalizeTripTypeId($request->trip_type_id),
            'hotel_condition_id'        =>  $this->normalizeHotelConditionId($request->hotel_condition_id, $request->trip_type_id),
            'start_time'        =>  $this->normalizeTravelTime($request->start_time, $request->trip_type_id),
            'end_time'        =>  $this->normalizeTravelTime($request->end_time, $request->trip_type_id),
            'allowance'        =>  $this->resolveTravelAllowanceForSave($request, (int) $id_main),
            'total'        =>  $this->normalizeTravelMoneyValue($request->nominal_pengajuan ?? ''),
        );

        ReimbursementTravel::where('id', $id_travel)->update($form_data);

        //Update table  reimbursement_travel_details

        $currencies = is_array($request->currency) ? $request->currency : [];
        $count_ = count($currencies);
        $allowIncomplete = $this->travelItemAllowIncompleteForm();
        $draftFallbackCostTypeId = (int) (TravelType::min('id') ?: 0);
        $ownerUserId = (int) (Reimbursement::whereId($id_main)->value('id_user') ?? 0);

        $id_detail = $id_travel;
        DB::select( DB::raw("UPDATE reimbursement_travel_details SET status=0  WHERE reimbursement_travel_id = '$id_detail'"));

        for ($i=0; $i < $count_; $i++) {
            $costTypeId = isset($request->cost_type_id[$i]) ? trim((string) $request->cost_type_id[$i]) : '';
            $hasUploadedEvidence = count($this->getUploadedFilesByRow($request, $i)) > 0;
            if ($costTypeId === '') {
                if ($allowIncomplete && $hasUploadedEvidence && $draftFallbackCostTypeId > 0) {
                    $costTypeId = (string) $draftFallbackCostTypeId;
                } else {
                    $this->keepAttachmentsOfSkippedRow($request, $i, (int) $id_main, (int) $id_travel);
                    continue;
                }
            }

            $oldDetailId = 0;
            $legacyEvidence = '';
            $id_detail_ = $request->id_detail[$i] ?? '';
            if ($id_detail_ !== '' && ctype_digit((string) $id_detail_)) {
                $oldDetailId = (int) $id_detail_;
                $rowEv = DB::select(
                    'SELECT evidence FROM reimbursement_travel_details WHERE id = ? LIMIT 1',
                    [$oldDetailId]
                );
                $legacyEvidence = !empty($rowEv) ? ($rowEv[0]->evidence ?? '') : '';
            }

            $currencyCode = strtoupper(trim((string) ($request->currency[$i] ?? '')));
            if ($currencyCode === '') {
                $currencyCode = 'IDR';
            }
            $amountValue = $this->normalizeTravelAmountValue($request->amount[$i] ?? '');

            $this->guardAgainstDuplicateEvidenceFile($this->getUploadedFilesByRow($request, $i));
            $rowInvoice = $this->resolveTravelRowInvoiceNumber(
                $this->getUploadedFilesByRow($request, $i),
                $oldDetailId > 0 ? $oldDetailId : null,
                (string) $request->date,
                $request->amount[$i] ?? '',
                (string) ($request->reference_invoice[$i] ?? ''),
                $ownerUserId,
                (int) $id_main
            );

            $new = new ReimbursementTravelDetail;
            $new->reimbursement_id = $id_main;
            $new->reimbursement_travel_id = $id_detail;
            $new->cost_type_id = (int) $costTypeId;
            $new->destination = $request->destination[$i] ?? '';
            $new->remarks = $request->remarks[$i] ?? null;
            $new->payment_type = $request->payment_type[$i] ?? '';
            $new->no_invoice = $rowInvoice['no_invoice'];
            $new->reference_reimbursement_id = $rowInvoice['reference_reimbursement_id'];
            $rateValue = ($currencyCode === 'IDR') ? 1.0 : ((float) ($tripRateMap[$currencyCode] ?? 0));
            $computedIdrRate = $this->computeDetailIdrRate(
                $amountValue,
                $rateValue,
                $currencyCode,
                (string) ($request->payment_type[$i] ?? '')
            );

            $new->currency = $currencyCode;
            $new->amount = $amountValue;
            $new->idr_rate = $computedIdrRate;
            $new->tax = $this->normalizeTravelMoneyValue($request->tax[$i] ?? '0');
            $this->zeroExpenseForReferencedRow($new, $rowInvoice);
            $new->evidence = '';
            $new->status = 1;
            $new->save();

            $allAttachmentNames = $this->syncAttachmentsFromPreviousDetail(
                $request,
                $i,
                (int) $id_main,
                'travel',
                'reimbursement_travel_details',
                $oldDetailId,
                (int) $new->id,
                $legacyEvidence
            );
            $new->evidence = $allAttachmentNames[0] ?? '';
            $new->save();
        }

        $delete  = DB::select( DB::raw("DELETE FROM reimbursement_travel_details WHERE reimbursement_travel_id = '$id_detail' AND status=0"));

        $this->syncTravelDayTotalAfterDetailsSave((int) $id_detail);

        $total  = DB::select( DB::raw("SELECT sum(total) as total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;

        $form_data = array(
            'status'        =>  $status,
            'nominal_pengajuan' =>  $this->normalizeTravelMoneyValue($total ?? ''),
        );

        Reimbursement::where('id', $id_main)->update($form_data);
        $logRowReject = Reimbursement::find($id_main);
        ActivityLogger::log(
            'reimbursement-travel',
            $status == 9 ? 'reject' : 'update',
            $status == 9 ? 'Item reimbursement travel ditolak/diperbaharui' : 'Item reimbursement travel diperbaharui',
            $logRowReject ? $logRowReject->no_reimbursement : null,
            'reimbursement',
            $id_main,
            ['status' => $status]
        );


        $id_max = DB::select( DB::raw("SELECT max(id) as id_max FROM reimbursement_travel WHERE reimbursement_id='$id_travel'"))['0']->id_max;
        $travel_type = DB::select( DB::raw("SELECT travel_type FROM reimbursement WHERE id='$id_main'"))['0']->travel_type;

        if ($travel_type=='Domestic') {
            $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
        } else {
            // $allowance_ = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
            // $rate = DB::select( DB::raw("SELECT rate FROM travel_trip_rates WHERE reimbursement_id='$id_main' AND currency='USD'"))['0']->rate;
            // $allowance = $allowance_ * $rate; 
            $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;

        }

        $total_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC'"))['0']->total;
        $allowance_bdc = 0;
        $simcard_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 8"))['0']->total;
        $flight_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 4"))['0']->total;
        $rentalcar_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 3"))['0']->total;
        $hotel_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 1"))['0']->total;
        $toll_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 5"))['0']->total;
        $gasoline_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 7"))['0']->total;
        $taxi_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 2"))['0']->total;
        $train_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 6"))['0']->total;
        $tax_bdc  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC'"))['0']->total;
        $others_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 9"))['0']->total;

        $total_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash'"))['0']->total;
        $allowance_cash = $allowance;
        $simcard_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 8"))['0']->total;
        $flight_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 4"))['0']->total;
        $rentalcar_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 3"))['0']->total;
        $hotel_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 1"))['0']->total;
        $toll_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 5"))['0']->total;
        $gasoline_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 7"))['0']->total;
        $taxi_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 2"))['0']->total;
        $train_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 6"))['0']->total;
        $tax_cash  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash'"))['0']->total;
        $others_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 9"))['0']->total;

        $form_report = array(
            'total_bdc'        =>  $total_bdc ?? 0,
            'allowance_bdc'        =>  $allowance_bdc,
            'simcard_bdc'        =>  $simcard_bdc ?? 0,
            'flight_bdc'        =>  $flight_bdc ?? 0,
            'rentalcar_bdc'        =>  $rentalcar_bdc ?? 0,
            'hotel_bdc'        =>  $hotel_bdc ?? 0,
            'toll_bdc'        =>  $toll_bdc ?? 0,
            'gasoline_bdc'        =>  $gasoline_bdc ?? 0,
            'taxi_bdc'        =>  $taxi_bdc ?? 0,
            'train_bdc'        =>  $train_bdc ?? 0,
            'tax_bdc'        =>  $tax_bdc ?? 0,
            'others_bdc'        =>  $others_bdc ?? 0,
            'total_cash'        =>  $total_cash ?? 0,
            'allowance_cash'        =>  $allowance_cash,
            'simcard_cash'        =>  $simcard_cash ?? 0,
            'flight_cash'        =>  $flight_cash ?? 0,
            'rentalcar_cash'        =>  $rentalcar_cash ?? 0,
            'hotel_cash'        =>  $hotel_cash ?? 0,
            'toll_cash'        =>  $toll_cash ?? 0,
            'gasoline_cash'        =>  $gasoline_cash ?? 0,
            'taxi_cash'        =>  $taxi_cash ?? 0,
            'train_cash'        =>  $train_cash ?? 0,
            'tax_cash'        =>  $tax_cash ?? 0,
            'others_cash'        =>  $others_cash ?? 0,
        ); 
    
        Reimbursement::whereId($id_main)->update($form_report);
        if($request->id_user == $request->id_editor) {
          if ($sendSubmissionNotifications && $status === 0) {
              $data = Reimbursement::find($id_main);
              $user = \App\User::where('id', $data->id_user)->first();
              $curl = \Curl::to('https://api.fonnte.com/send')
                  ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                  ->withData([
                      'target' => FonnteMessenger::normalizePhone($user->phoneNumber),
                      'message' =>
                          "Hai *" .
                          $user->name .
                          "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                          $data->no_reimbursement .
                          "* sebesar *Rp " .
                          number_format($data->nominal_pengajuan, 0, ',', '.') .
                          "* telah diajukan.\n\nSaat ini sedang menunggu Proses Verifikasi oleh Head Department.\n\nTerima kasih.
                          \n\nKlik untuk melihat detail pengajuan : " .
                          url('/reimbursement-travel/' . $data->id),
                  ])->post();

              $dirops = \App\User::where('jabatan', 'Direktur Operasional')->where(function ($query) use ($user) {
                      $query->where('departmentId', $user->departmentId)->orWhere('departmentId', null);
                      })->get();

              $id_approval  = $user->id_approval;
              $approval = DB::select(DB::raw("SELECT * FROM users WHERE id='$id_approval'"));

              if (!empty($approval)) {
                  $curl = \Curl::to('https://api.fonnte.com/send')
                      ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                      ->withData([
                          'target' => FonnteMessenger::normalizePhone($approval[0]->phoneNumber),
                          'message' =>
                              "Hai *" .
                              $approval[0]->name .
                              "*,\n\nPengajuan reimbursement nama *".$user->name."* dengan nomor *" .
                              $data->no_reimbursement .
                              "* sebesar *Rp " .
                              number_format($data->nominal_pengajuan, 0, ',', '.') .
                              "* telah diajukan kembali.\n\nSaat ini sedang menunggu Proses *Verifikasi Anda*.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
                              url('/reimbursement-travel/' . $data->id),
                      ])->post();
              }
          }
        }

        return $this->respondAfterTravelSave($request, $return);
    }

    public function updateItemReject(Request $request, $id_main, $id_travel)
    {
        $id_travel = $this->resolveActiveTravelId($request, (int) $id_main, (int) $id_travel);

        $currentStatus = (int) (Reimbursement::whereId($id_main)->value('status') ?? 9);
        $actions = $this->applyTravelFormActionFallback($currentStatus, $this->parseTravelFormActions());
        $resolved = $this->resolveTravelItemSaveStatus($currentStatus, $actions);
        $status = $resolved['status'];
        $sendSubmissionNotifications = $resolved['sendSubmissionNotifications'];

        if (isset($_POST['save_finance'])) {
            $status = 1;
            $sendSubmissionNotifications = false;
            $return = back()->with(['success' => "Reimbursement Successfully Updated"]);
        } elseif ($resolved['notif'] === 'redirect') {
            $return = redirect('reimbursement-travel/add-item/'.$id_main.'?new=1');
        } elseif ($sendSubmissionNotifications && $status === 0) {
            $return = redirect('reimbursement-travel')->with(['success' => $resolved['notif']]);
        } else {
            $return = back()->with(['success' => $resolved['notif']]);
        }

        $this->validateTravelReimbursementItemRequest($request, $this->travelItemAllowIncompleteForm());

        $remark = $request->remark;
        $reimbursement_department_id = $request->reimbursement_department_id;

        //Update table reimbursement

        $form_data = array(
            'remark'        =>  $request->remark,
            'reimbursement_department_id'        =>  $request->reimbursement_department_id,
            'date'        =>  $request->date,
        );

        Reimbursement::whereId($id_main)->update($form_data);

        $this->syncTripRatesFromMainForm($request, (int) $id_main);

        //Update table  reimbursement_travel

        $form_data = array(
            'date'        =>  $request->date,
            'purpose'        =>  $request->purpose,
            'trip_type_id'        =>  $this->normalizeTripTypeId($request->trip_type_id),
            'hotel_condition_id'        =>  $this->normalizeHotelConditionId($request->hotel_condition_id, $request->trip_type_id),
            'start_time'        =>  $this->normalizeTravelTime($request->start_time, $request->trip_type_id),
            'end_time'        =>  $this->normalizeTravelTime($request->end_time, $request->trip_type_id),
            'allowance'        =>  $this->resolveTravelAllowanceForSave($request, (int) $id_main),
            'total'        =>  $this->normalizeTravelMoneyValue($request->nominal_pengajuan ?? ''),
        );

        ReimbursementTravel::where('id', $id_travel)->update($form_data);

        //Update table  reimbursement_travel_details

        $currencies = is_array($request->currency) ? $request->currency : [];
        $count_ = count($currencies);
        $ownerUserId = (int) (Reimbursement::whereId($id_main)->value('id_user') ?? 0);

        $id_detail = $id_travel;
        DB::select( DB::raw("UPDATE reimbursement_travel_details SET status=0  WHERE reimbursement_travel_id = '$id_detail'"));

        for ($i=0; $i < $count_; $i++) {
            $costTypeId = isset($request->cost_type_id[$i]) ? trim((string) $request->cost_type_id[$i]) : '';
            if ($costTypeId === '') {
                $this->keepAttachmentsOfSkippedRow($request, $i, (int) $id_main, (int) $id_travel);
                continue;
            }

            $oldDetailId = 0;
            $legacyEvidence = '';
            $id_detail_ = $request->id_detail[$i] ?? '';
            if ($id_detail_ !== '' && ctype_digit((string) $id_detail_)) {
                $oldDetailId = (int) $id_detail_;
                $rowEv = DB::select(
                    'SELECT evidence FROM reimbursement_travel_details WHERE id = ? LIMIT 1',
                    [$oldDetailId]
                );
                $legacyEvidence = !empty($rowEv) ? ($rowEv[0]->evidence ?? '') : '';
            }

            $this->guardAgainstDuplicateEvidenceFile($this->getUploadedFilesByRow($request, $i));
            $rowInvoice = $this->resolveTravelRowInvoiceNumber(
                $this->getUploadedFilesByRow($request, $i),
                $oldDetailId > 0 ? $oldDetailId : null,
                (string) $request->date,
                $request->amount[$i] ?? '',
                (string) ($request->reference_invoice[$i] ?? ''),
                $ownerUserId,
                (int) $id_main
            );

            $new = new ReimbursementTravelDetail;
            $new->reimbursement_id = $id_main;
            $new->reimbursement_travel_id = $id_detail;
            $new->cost_type_id = (int) $costTypeId;
            $new->destination = $request->destination[$i] ?? '';
            $new->remarks = $request->remarks[$i] ?? null;
            $new->payment_type = $request->payment_type[$i] ?? '';
            $new->no_invoice = $rowInvoice['no_invoice'];
            $new->reference_reimbursement_id = $rowInvoice['reference_reimbursement_id'];
            $new->currency = $request->currency[$i] ?? '';
            $new->idr_rate = $this->normalizeTravelMoneyValue($request->idr_rate[$i] ?? '');
            $new->amount = $this->normalizeTravelAmountValue($request->amount[$i] ?? '');
            $new->tax = $this->normalizeTravelMoneyValue($request->tax[$i] ?? '0');
            $this->zeroExpenseForReferencedRow($new, $rowInvoice);
            $new->evidence = '';
            $new->status = 1;
            $new->save();

            $allAttachmentNames = $this->syncAttachmentsFromPreviousDetail(
                $request,
                $i,
                (int) $id_main,
                'travel',
                'reimbursement_travel_details',
                $oldDetailId,
                (int) $new->id,
                $legacyEvidence
            );
            $new->evidence = $allAttachmentNames[0] ?? '';
            $new->save();
        }

        $delete  = DB::select( DB::raw("DELETE FROM reimbursement_travel_details WHERE reimbursement_travel_id = '$id_detail' AND status=0"));

        $this->syncTravelDayTotalAfterDetailsSave((int) $id_detail);

        $total  = DB::select( DB::raw("SELECT sum(total) as total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;

        $form_data = array(
            'status'        =>  $status,
            'nominal_pengajuan' =>  $this->normalizeTravelMoneyValue($total ?? ''),
        );

        Reimbursement::where('id', $id_main)->update($form_data);
        $logRowApproval = Reimbursement::find($id_main);
        ActivityLogger::log(
            'reimbursement-travel',
            'approve',
            'Item reimbursement travel disetujui/diperbaharui',
            $logRowApproval ? $logRowApproval->no_reimbursement : null,
            'reimbursement',
            $id_main,
            ['status' => $status]
        );


        $id_max = DB::select( DB::raw("SELECT max(id) as id_max FROM reimbursement_travel WHERE reimbursement_id='$id_travel'"))['0']->id_max;
        $travel_type = DB::select( DB::raw("SELECT travel_type FROM reimbursement WHERE id='$id_main'"))['0']->travel_type;

        if ($travel_type=='Domestic') {
            $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
        } else {
            // $allowance_ = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
            // $rate = DB::select( DB::raw("SELECT rate FROM travel_trip_rates WHERE reimbursement_id='$id_main' AND currency='USD'"))['0']->rate;
            // $allowance = $allowance_ * $rate; 
            $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;

        }

        $total_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC'"))['0']->total;
        $allowance_bdc = 0;
        $simcard_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 8"))['0']->total;
        $flight_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 4"))['0']->total;
        $rentalcar_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 3"))['0']->total;
        $hotel_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 1"))['0']->total;
        $toll_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 5"))['0']->total;
        $gasoline_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 7"))['0']->total;
        $taxi_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 2"))['0']->total;
        $train_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 6"))['0']->total;
        $tax_bdc  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC'"))['0']->total;
        $others_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 9"))['0']->total;

        $total_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash'"))['0']->total;
        $allowance_cash = $allowance;
        $simcard_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 8"))['0']->total;
        $flight_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 4"))['0']->total;
        $rentalcar_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 3"))['0']->total;
        $hotel_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 1"))['0']->total;
        $toll_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 5"))['0']->total;
        $gasoline_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 7"))['0']->total;
        $taxi_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 2"))['0']->total;
        $train_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 6"))['0']->total;
        $tax_cash  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash'"))['0']->total;
        $others_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 9"))['0']->total;

        $form_report = array(
            'total_bdc'        =>  $total_bdc ?? 0,
            'allowance_bdc'        =>  $allowance_bdc,
            'simcard_bdc'        =>  $simcard_bdc ?? 0,
            'flight_bdc'        =>  $flight_bdc ?? 0,
            'rentalcar_bdc'        =>  $rentalcar_bdc ?? 0,
            'hotel_bdc'        =>  $hotel_bdc ?? 0,
            'toll_bdc'        =>  $toll_bdc ?? 0,
            'gasoline_bdc'        =>  $gasoline_bdc ?? 0,
            'taxi_bdc'        =>  $taxi_bdc ?? 0,
            'train_bdc'        =>  $train_bdc ?? 0,
            'tax_bdc'        =>  $tax_bdc ?? 0,
            'others_bdc'        =>  $others_bdc ?? 0,
            'total_cash'        =>  $total_cash ?? 0,
            'allowance_cash'        =>  $allowance_cash,
            'simcard_cash'        =>  $simcard_cash ?? 0,
            'flight_cash'        =>  $flight_cash ?? 0,
            'rentalcar_cash'        =>  $rentalcar_cash ?? 0,
            'hotel_cash'        =>  $hotel_cash ?? 0,
            'toll_cash'        =>  $toll_cash ?? 0,
            'gasoline_cash'        =>  $gasoline_cash ?? 0,
            'taxi_cash'        =>  $taxi_cash ?? 0,
            'train_cash'        =>  $train_cash ?? 0,
            'tax_cash'        =>  $tax_cash ?? 0,
            'others_cash'        =>  $others_cash ?? 0,
        ); 
    
        Reimbursement::whereId($id_main)->update($form_report);
      
        if ($sendSubmissionNotifications && $status === 0) {
              $data = Reimbursement::find($id_main);
              $user = \App\User::where('id', $data->id_user)->first();
              $curl = \Curl::to('https://api.fonnte.com/send')
                  ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                  ->withData([
                      'target' => FonnteMessenger::normalizePhone($user->phoneNumber),
                      'message' =>
                          "Hai *" .
                          $user->name .
                          "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                          $data->no_reimbursement .
                          "* sebesar *Rp " .
                          number_format($data->nominal_pengajuan, 0, ',', '.') .
                          "* telah diajukan kembali.\n\nSaat ini sedang menunggu Proses Verifikasi oleh Head Department.\n\nTerima kasih.
                          \n\nKlik untuk melihat detail pengajuan : " .
                          url('/reimbursement-travel/' . $data->id),
                  ])->post();

              $dirops = \App\User::where('jabatan', 'Direktur Operasional')->where(function ($query) use ($user) {
                      $query->where('departmentId', $user->departmentId)->orWhere('departmentId', null);
                      })->get();

              $id_approval  = $user->id_approval;
              $approval = DB::select(DB::raw("SELECT * FROM users WHERE id='$id_approval'"));

              if (!empty($approval)) {
                  $curl = \Curl::to('https://api.fonnte.com/send')
                      ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                      ->withData([
                          'target' => FonnteMessenger::normalizePhone($approval[0]->phoneNumber),
                          'message' =>
                              "Hai *" .
                              $approval[0]->name .
                              "*,\n\nPengajuan reimbursement nama *".$user->name."* dengan nomor *" .
                              $data->no_reimbursement .
                              "* sebesar *Rp " .
                              number_format($data->nominal_pengajuan, 0, ',', '.') .
                              "* telah diajukan kembali.\n\nSaat ini sedang menunggu Proses *Verifikasi Anda*.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
                              url('/reimbursement-travel/' . $data->id),
                      ])->post();
              }
        }

        return $this->respondAfterTravelSave($request, $return);
    }

    public function updateItemApproval(Request $request, $id_main, $id_travel)
    {
        $id_travel = $this->resolveActiveTravelId($request, (int) $id_main, (int) $id_travel);

        $currentStatus = (int) (Reimbursement::whereId($id_main)->value('status') ?? 0);
        $user = auth()->user();
        $jabatan = (string) $user->jabatan;

        if ($jabatan === 'Direktur Operasional') {
            $status = 1;
        } elseif (in_array($jabatan, ['Finance', 'HR', 'HR GA'], true)) {
            $status = 2;
        } elseif ($jabatan === 'Finance Supervisor' && $currentStatus === 2) {
            $status = 11;
        } elseif (in_array($jabatan, ['Finance Manager', 'Owner'], true) && $currentStatus === 11) {
            $status = 3;
        } elseif ($jabatan === 'Owner' && $currentStatus === 2) {
            $status = 3;
        } else {
            $status = $currentStatus > 0 ? $currentStatus : 3;
        }

        $this->validateTravelReimbursementItemRequest($request, $this->travelItemAllowIncompleteForm());

        $remark = $request->remark;
        $reimbursement_department_id = $request->reimbursement_department_id;

        //Update table reimbursement

        $form_data = array(
            'remark'        =>  $request->remark,
            'reimbursement_department_id'        =>  $request->reimbursement_department_id,
            'date'        =>  $request->date,
        );

        Reimbursement::whereId($id_main)->update($form_data);

        $this->syncTripRatesFromMainForm($request, (int) $id_main);

        //Update table  reimbursement_travel

        $form_data = array(
            'date'        =>  $request->date,
            'purpose'        =>  $request->purpose,
            'trip_type_id'        =>  $this->normalizeTripTypeId($request->trip_type_id),
            'hotel_condition_id'        =>  $this->normalizeHotelConditionId($request->hotel_condition_id, $request->trip_type_id),
            'start_time'        =>  $this->normalizeTravelTime($request->start_time, $request->trip_type_id),
            'end_time'        =>  $this->normalizeTravelTime($request->end_time, $request->trip_type_id),
            'allowance'        =>  $this->resolveTravelAllowanceForSave($request, (int) $id_main),
            'total'        =>  $this->normalizeTravelMoneyValue($request->nominal_pengajuan ?? ''),
        );

        ReimbursementTravel::where('id', $id_travel)->update($form_data);

        //Update table  reimbursement_travel_details

        $currencies = is_array($request->currency) ? $request->currency : [];
        $count_ = count($currencies);
        $ownerUserId = (int) (Reimbursement::whereId($id_main)->value('id_user') ?? 0);

        $id_detail = $id_travel;
        DB::select( DB::raw("UPDATE reimbursement_travel_details SET status=0  WHERE reimbursement_travel_id = '$id_detail'"));

        for ($i=0; $i < $count_; $i++) {
            $costTypeId = isset($request->cost_type_id[$i]) ? trim((string) $request->cost_type_id[$i]) : '';
            if ($costTypeId === '') {
                $this->keepAttachmentsOfSkippedRow($request, $i, (int) $id_main, (int) $id_travel);
                continue;
            }

            $oldDetailId = 0;
            $legacyEvidence = '';
            $id_detail_ = $request->id_detail[$i] ?? '';
            if ($id_detail_ !== '' && ctype_digit((string) $id_detail_)) {
                $oldDetailId = (int) $id_detail_;
                $rowEv = DB::select(
                    'SELECT evidence FROM reimbursement_travel_details WHERE id = ? LIMIT 1',
                    [$oldDetailId]
                );
                $legacyEvidence = !empty($rowEv) ? ($rowEv[0]->evidence ?? '') : '';
            }

            $this->guardAgainstDuplicateEvidenceFile($this->getUploadedFilesByRow($request, $i));
            $rowInvoice = $this->resolveTravelRowInvoiceNumber(
                $this->getUploadedFilesByRow($request, $i),
                $oldDetailId > 0 ? $oldDetailId : null,
                (string) $request->date,
                $request->amount[$i] ?? '',
                (string) ($request->reference_invoice[$i] ?? ''),
                $ownerUserId,
                (int) $id_main
            );

            $new = new ReimbursementTravelDetail;
            $new->reimbursement_id = $id_main;
            $new->reimbursement_travel_id = $id_detail;
            $new->cost_type_id = (int) $costTypeId;
            $new->destination = $request->destination[$i] ?? '';
            $new->remarks = $request->remarks[$i] ?? null;
            $new->payment_type = $request->payment_type[$i] ?? '';
            $new->no_invoice = $rowInvoice['no_invoice'];
            $new->reference_reimbursement_id = $rowInvoice['reference_reimbursement_id'];
            $new->currency = $request->currency[$i] ?? '';
            $new->idr_rate = $this->normalizeTravelMoneyValue($request->idr_rate[$i] ?? '');
            $new->amount = $this->normalizeTravelAmountValue($request->amount[$i] ?? '');
            $new->tax = $this->normalizeTravelMoneyValue($request->tax[$i] ?? '0');
            $this->zeroExpenseForReferencedRow($new, $rowInvoice);
            $new->evidence = '';
            $new->status = 1;
            $new->save();

            $allAttachmentNames = $this->syncAttachmentsFromPreviousDetail(
                $request,
                $i,
                (int) $id_main,
                'travel',
                'reimbursement_travel_details',
                $oldDetailId,
                (int) $new->id,
                $legacyEvidence
            );
            $new->evidence = $allAttachmentNames[0] ?? '';
            $new->save();
        }

        $delete  = DB::select( DB::raw("DELETE FROM reimbursement_travel_details WHERE reimbursement_travel_id = '$id_detail' AND status=0"));

        $this->syncTravelDayTotalAfterDetailsSave((int) $id_detail);

        $total  = DB::select( DB::raw("SELECT sum(total) as total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;

        $form_data = array(
            'status'        =>  $status,
            'nominal_pengajuan' =>  $this->normalizeTravelMoneyValue($total ?? ''),
        );

        if ($status === 1 && $jabatan === 'Direktur Operasional') {
            $form_data['mengetahui_op'] = $user->name;
        } elseif ($status === 2 && in_array($jabatan, ['Finance', 'HR', 'HR GA'], true)) {
            $form_data['mengetahui_finance'] = $user->name;
        } elseif ($status === 11 && $jabatan === 'Finance Supervisor') {
            $form_data['menyetujui_finance_supervisor'] = $user->name;
        } elseif ($status === 3 && in_array($jabatan, ['Finance Manager', 'Owner'], true)) {
            $form_data['mengetahui_owner'] = $user->name;
        }

        Reimbursement::where('id', $id_main)->update($form_data);


        $id_max = DB::select( DB::raw("SELECT max(id) as id_max FROM reimbursement_travel WHERE reimbursement_id='$id_travel'"))['0']->id_max;
        $travel_type = DB::select( DB::raw("SELECT travel_type FROM reimbursement WHERE id='$id_main'"))['0']->travel_type;

        if ($travel_type=='Domestic') {
            $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
        } else {
            // $allowance_ = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
            // $rate = DB::select( DB::raw("SELECT rate FROM travel_trip_rates WHERE reimbursement_id='$id_main' AND currency='USD'"))['0']->rate;
            // $allowance = $allowance_ * $rate; 
            $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;

        }

        $total_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC'"))['0']->total;
        $allowance_bdc = 0;
        $simcard_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 8"))['0']->total;
        $flight_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 4"))['0']->total;
        $rentalcar_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 3"))['0']->total;
        $hotel_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 1"))['0']->total;
        $toll_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 5"))['0']->total;
        $gasoline_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 7"))['0']->total;
        $taxi_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 2"))['0']->total;
        $train_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 6"))['0']->total;
        $tax_bdc  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC'"))['0']->total;
        $others_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='BDC' AND cost_type_id = 9"))['0']->total;

        $total_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash'"))['0']->total;
        $allowance_cash = $allowance;
        $simcard_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 8"))['0']->total;
        $flight_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 4"))['0']->total;
        $rentalcar_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 3"))['0']->total;
        $hotel_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 1"))['0']->total;
        $toll_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 5"))['0']->total;
        $gasoline_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 7"))['0']->total;
        $taxi_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 2"))['0']->total;
        $train_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 6"))['0']->total;
        $tax_cash  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash'"))['0']->total;
        $others_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_main' AND payment_type='Cash' AND cost_type_id = 9"))['0']->total;

        $form_report = array(
            'total_bdc'        =>  $total_bdc ?? 0,
            'allowance_bdc'        =>  $allowance_bdc,
            'simcard_bdc'        =>  $simcard_bdc ?? 0,
            'flight_bdc'        =>  $flight_bdc ?? 0,
            'rentalcar_bdc'        =>  $rentalcar_bdc ?? 0,
            'hotel_bdc'        =>  $hotel_bdc ?? 0,
            'toll_bdc'        =>  $toll_bdc ?? 0,
            'gasoline_bdc'        =>  $gasoline_bdc ?? 0,
            'taxi_bdc'        =>  $taxi_bdc ?? 0,
            'train_bdc'        =>  $train_bdc ?? 0,
            'tax_bdc'        =>  $tax_bdc ?? 0,
            'others_bdc'        =>  $others_bdc ?? 0,
            'total_cash'        =>  $total_cash ?? 0,
            'allowance_cash'        =>  $allowance_cash,
            'simcard_cash'        =>  $simcard_cash ?? 0,
            'flight_cash'        =>  $flight_cash ?? 0,
            'rentalcar_cash'        =>  $rentalcar_cash ?? 0,
            'hotel_cash'        =>  $hotel_cash ?? 0,
            'toll_cash'        =>  $toll_cash ?? 0,
            'gasoline_cash'        =>  $gasoline_cash ?? 0,
            'taxi_cash'        =>  $taxi_cash ?? 0,
            'train_cash'        =>  $train_cash ?? 0,
            'tax_cash'        =>  $tax_cash ?? 0,
            'others_cash'        =>  $others_cash ?? 0,
        ); 
    
        Reimbursement::whereId($id_main)->update($form_report);
        
        $data = Reimbursement::find($id_main);
        $applicant = \App\User::where('id', $data->id_user)->first();

        if (auth()->user()->jabatan=='Direktur Operasional') {
            $curl = \Curl::to('https://api.fonnte.com/send')
            ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
            ->withData([
                'target' => FonnteMessenger::normalizePhone($applicant->phoneNumber),
                'message' =>
                    "Hai *" .
                    $applicant->name .
                    "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                    $data->no_reimbursement .
                    "* sebesar *Rp " .
                    number_format($data->nominal_pengajuan, 0, ',', '.') .
                    "* telah diterima oleh *" .
                    auth()->user()->name  .
                    " (Head Department)* .\n\nSaat ini sedang menunggu Proses Verifikasi oleh HR GA.\n\nTerima kasih.
                       \n\nKlik untuk melihat detail pengajuan : " .
                    url('/reimbursement-driver/' . $data->id),
            ])
            ->post();

            $hr_ga = DB::select(DB::raw("SELECT * FROM users WHERE jabatan='Finance'"));

            foreach($hr_ga as $hr) {

                $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($hr->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $hr->name .
                            "*,\n\nPengajuan reimbursement nama *".$applicant->name."* dengan nomor *" .
                            $data->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($data->nominal_pengajuan, 0, ',', '.') .
                            "* telah diterima oleh Head Department.\n\nSaat ini sedang menunggu Proses Verifikasi Anda.\n\nTerima kasih.
                             \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-driver/' . $data->id),
                    ])
                    ->post();
            }
        }

        if (auth()->user()->jabatan=='Finance' || auth()->user()->jabatan=='Finance Supervisor') {
            $curl = \Curl::to('https://api.fonnte.com/send')
            ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
            ->withData([
                'target' => FonnteMessenger::normalizePhone($applicant->phoneNumber),
                'message' =>
                    "Hai *" .
                    $applicant->name .
                    "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                    $data->no_reimbursement .
                    "* sebesar *Rp " .
                    number_format($data->nominal_pengajuan, 0, ',', '.') .
                    "* telah diterima oleh *" .
                    auth()->user()->name  .
                    " (HR GA)* .\n\nSaat ini sedang menunggu Proses Verifikasi oleh Finance Supervisor.\n\nTerima kasih.
                       \n\nKlik untuk melihat detail pengajuan : " .
                    url('/reimbursement-driver/' . $data->id),
            ])
            ->post();

            $finance = DB::select(DB::raw("SELECT * FROM users WHERE jabatan='Owner'"));

            foreach($finance as $fn) {

                $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($fn->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $fn->name .
                            "*,\n\nPengajuan reimbursement nama *".$applicant->name."* dengan nomor *" .
                            $data->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($data->nominal_pengajuan, 0, ',', '.') .
                            "* telah diterima oleh Finance.\n\nSaat ini sedang menunggu Proses Verifikasi Anda.\n\nTerima kasih.
                             \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-driver/' . $data->id),
                    ])
                    ->post();
            }
        }

        if (auth()->user()->jabatan=='Owner') {
            $curl = \Curl::to('https://api.fonnte.com/send')
            ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
            ->withData([
                'target' => FonnteMessenger::normalizePhone($applicant->phoneNumber),
                'message' =>
                    "Hai *" .
                    $applicant->name .
                    "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                    $data->no_reimbursement .
                    "* sebesar *Rp " .
                    number_format($data->nominal_pengajuan, 0, ',', '.') .
                    "* telah diterima oleh *" .
                    auth()->user()->name  .
                    " (Finance)* .\n\nSaat ini sedang menunggu Proses Pencairan oleh Finance.\n\nTerima kasih.
                       \n\nKlik untuk melihat detail pengajuan : " .
                    url('/reimbursement-driver/' . $data->id),
            ])
            ->post();

            $finance = DB::select(DB::raw("SELECT * FROM users WHERE jabatan='Owner'"));

            foreach($finance as $fn) {

                $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($fn->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $fn->name .
                            "*,\n\nPengajuan reimbursement nama *".$applicant->name."* dengan nomor *" .
                            $data->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($data->nominal_pengajuan, 0, ',', '.') .
                            "* telah disetujui oleh Finance.\n\nSilahkan lakukan proses Pencairan.\n\nTerima kasih.
                             \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-driver/' . $data->id),
                    ])
                    ->post();
            }
        }
        
        return $this->respondAfterTravelSave($request, redirect('reimbursement-travel-approval')->with(['success' => "Reimbursement Successfully Submitted"]));
    }

    
    
    function approve(Request $requset, $id) {
        $data = Reimbursement::find($id);
        if(!$data)
            return redirect()->back()->withErrors(['Reimbursement tidak ditemukan']);

        $user = auth()->user();
        $isSuperadmin = in_array($user->jabatan, ['superadmin', 'admin'], true);

        if ((int) auth()->id() === (int) $data->id_user && !$isSuperadmin) {
            return redirect()->back()->withErrors(['Anda tidak dapat menyetujui pengajuan reimbursement yang Anda buat sendiri.']);
        }

        if($data->status == 0 && ($user->jabatan == "Direktur Operasional" || $isSuperadmin)) {
            if ($user->jabatan == "Direktur Operasional" && !$user->isHeadDeptApproverForSubmitter((int) $data->id_user)) {
                return redirect()->back()->withErrors(['Anda bukan Head Department yang ditunjuk untuk pengajuan ini.']);
            }
            $data->update([
                'status' => 1,
                'mengetahui_op' => $user->name
            ]);
        }
        if($data->status == 1 && in_array($user->jabatan, ["Finance", "HR", "HR GA", "superadmin", "admin"], true)) {
            $data->update([
                'status' => 2,
                'mengetahui_finance' => $user->name
            ]);
        }
        if ($data->status == 2 && $user->jabatan === 'Finance Supervisor') {
            $data->update([
                'status' => 11,
                'menyetujui_finance_supervisor' => $user->name,
            ]);
        } elseif ($data->status == 2 && in_array($user->jabatan, ['Owner', 'superadmin', 'admin'], true)) {
            $data->update([
                'status' => 3,
                'mengetahui_owner' => $user->name,
            ]);
        } elseif ($data->status == 11 && in_array($user->jabatan, ['Finance Manager', 'Owner', 'superadmin', 'admin'], true)) {
            $data->update([
                'status' => 3,
                'mengetahui_owner' => $user->name,
            ]);
        }
        ActivityLogger::log(
            'reimbursement-travel',
            'approve',
            'Reimbursement travel disetujui',
            $data->no_reimbursement,
            'reimbursement',
            $data->id,
            ['status' => $data->status]
        );
        return redirect()->back()->with(['success' => "Berhasil disetujui"]);
    }

    function print(Request $request) {

        if (isset($request->selected)) {

            $selected =  explode(',', $request->selected);
            $data = Reimbursement::select('*', 'reimbursement.date AS tgl')->orderBy('reimbursement.no_reimbursement','desc')->whereIn('id', $selected);
            $head_dept = $data->first()->mengetahui_op;
          
            $bdc = Reimbursement::selectRaw('SUM(total_bdc) as total')->whereIn('id', $selected);
            $allowance_bdc = Reimbursement::selectRaw('SUM(allowance_bdc) as total')->whereIn('id', $selected); 
            $simcard_bdc = Reimbursement::selectRaw('SUM(simcard_bdc) as total')->whereIn('id', $selected); 
            $flight_bdc = Reimbursement::selectRaw('SUM(flight_bdc) as total')->whereIn('id', $selected); 
            $rentalcar_bdc = Reimbursement::selectRaw('SUM(rentalcar_bdc) as total')->whereIn('id', $selected); 
            $hotel_bdc = Reimbursement::selectRaw('SUM(hotel_bdc) as total')->whereIn('id', $selected); 
            $toll_bdc = Reimbursement::selectRaw('SUM(toll_bdc) as total')->whereIn('id', $selected); 
            $gasoline_bdc = Reimbursement::selectRaw('SUM(gasoline_bdc) as total')->whereIn('id', $selected); 
            $taxi_bdc = Reimbursement::selectRaw('SUM(taxi_bdc) as total')->whereIn('id', $selected); 
            $train_bdc = Reimbursement::selectRaw('SUM(train_bdc) as total')->whereIn('id', $selected); 
            $tax_bdc = Reimbursement::selectRaw('SUM(tax_bdc) as total')->whereIn('id', $selected); 
            $others_bdc = Reimbursement::selectRaw('SUM(others_bdc) as total')->whereIn('id', $selected); 
            $total_cash = Reimbursement::selectRaw('SUM(total_cash) as total')->whereIn('id', $selected); 
            $allowance_cash = Reimbursement::selectRaw('SUM(allowance_cash) as total')->whereIn('id', $selected); 
            $simcard_cash = Reimbursement::selectRaw('SUM(simcard_cash) as total')->whereIn('id', $selected); 
            $flight_cash = Reimbursement::selectRaw('SUM(flight_cash) as total')->whereIn('id', $selected); 
            $rentalcar_cash = Reimbursement::selectRaw('SUM(rentalcar_cash) as total')->whereIn('id', $selected); 
            $hotel_cash = Reimbursement::selectRaw('SUM(hotel_cash) as total')->whereIn('id', $selected); 
            $toll_cash = Reimbursement::selectRaw('SUM(toll_cash) as total')->whereIn('id', $selected); 
            $gasoline_cash = Reimbursement::selectRaw('SUM(gasoline_cash) as total')->whereIn('id', $selected); 
            $taxi_cash = Reimbursement::selectRaw('SUM(taxi_cash) as total')->whereIn('id', $selected); 
            $train_cash = Reimbursement::selectRaw('SUM(train_cash) as total')->whereIn('id', $selected); 
            $tax_cash = Reimbursement::selectRaw('SUM(tax_cash) as total')->whereIn('id', $selected); 
            $others_cash = Reimbursement::selectRaw('SUM(others_cash) as total')->whereIn('id', $selected); 


        } else {

            $data = Reimbursement::select('*', 'reimbursement.date AS tgl')->orderBy('reimbursement.no_reimbursement','desc');
            $id_user = $_GET['driver'];
            $head_dept = DB::select( DB::raw("SELECT nama_approval FROM users WHERE id = '$id_user'"))['0']->nama_approval;
            $bdc = Reimbursement::selectRaw('SUM(total_bdc) as total');
            $allowance_bdc = Reimbursement::selectRaw('SUM(allowance_bdc) as total'); 
            $simcard_bdc = Reimbursement::selectRaw('SUM(simcard_bdc) as total'); 
            $flight_bdc = Reimbursement::selectRaw('SUM(flight_bdc) as total'); 
            $rentalcar_bdc = Reimbursement::selectRaw('SUM(rentalcar_bdc) as total'); 
            $hotel_bdc = Reimbursement::selectRaw('SUM(hotel_bdc) as total'); 
            $toll_bdc = Reimbursement::selectRaw('SUM(toll_bdc) as total'); 
            $gasoline_bdc = Reimbursement::selectRaw('SUM(gasoline_bdc) as total'); 
            $taxi_bdc = Reimbursement::selectRaw('SUM(taxi_bdc) as total'); 
            $train_bdc = Reimbursement::selectRaw('SUM(train_bdc) as total'); 
            $tax_bdc = Reimbursement::selectRaw('SUM(tax_bdc) as total'); 
            $others_bdc = Reimbursement::selectRaw('SUM(others_bdc) as total'); 
            $total_cash = Reimbursement::selectRaw('SUM(total_cash) as total'); 
            $allowance_cash = Reimbursement::selectRaw('SUM(allowance_cash) as total'); 
            $simcard_cash = Reimbursement::selectRaw('SUM(simcard_cash) as total'); 
            $flight_cash = Reimbursement::selectRaw('SUM(flight_cash) as total'); 
            $rentalcar_cash = Reimbursement::selectRaw('SUM(rentalcar_cash) as total'); 
            $hotel_cash = Reimbursement::selectRaw('SUM(hotel_cash) as total'); 
            $toll_cash = Reimbursement::selectRaw('SUM(toll_cash) as total'); 
            $gasoline_cash = Reimbursement::selectRaw('SUM(gasoline_cash) as total'); 
            $taxi_cash = Reimbursement::selectRaw('SUM(taxi_cash) as total'); 
            $train_cash = Reimbursement::selectRaw('SUM(train_cash) as total'); 
            $tax_cash = Reimbursement::selectRaw('SUM(tax_cash) as total'); 
            $others_cash = Reimbursement::selectRaw('SUM(others_cash) as total'); 
           

            
            if(isset($request->start)) {
                $data = $data->whereDate('reimbursement.created_at','>=',$request->start);
                $bdc = $bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $allowance_bdc = $allowance_bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $simcard_bdc = $simcard_bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $flight_bdc = $flight_bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $rentalcar_bdc = $rentalcar_bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $hotel_bdc = $hotel_bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $toll_bdc = $toll_bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $gasoline_bdc = $gasoline_bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $taxi_bdc = $taxi_bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $train_bdc = $train_bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $tax_bdc = $tax_bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $others_bdc = $others_bdc->whereDate('reimbursement.created_at','>=',$request->start);
                $total_cash = $total_cash->whereDate('reimbursement.created_at','>=',$request->start);
                $allowance_cash = $allowance_cash->whereDate('reimbursement.created_at','>=',$request->start);
                $simcard_cash = $simcard_cash->whereDate('reimbursement.created_at','>=',$request->start);
                $flight_cash = $flight_cash->whereDate('reimbursement.created_at','>=',$request->start);
                $rentalcar_cash = $rentalcar_cash->whereDate('reimbursement.created_at','>=',$request->start);
                $hotel_cash = $hotel_cash->whereDate('reimbursement.created_at','>=',$request->start);
                $toll_cash = $toll_cash->whereDate('reimbursement.created_at','>=',$request->start);
                $gasoline_cash = $gasoline_cash->whereDate('reimbursement.created_at','>=',$request->start);
                $taxi_cash = $taxi_cash->whereDate('reimbursement.created_at','>=',$request->start);
                $train_cash = $train_cash->whereDate('reimbursement.created_at','>=',$request->start);
                $tax_cash = $tax_cash->whereDate('reimbursement.created_at','>=',$request->start);
                $others_cash = $others_cash->whereDate('reimbursement.created_at','>=',$request->start);
            }

            if(isset($request->end)) {
                $data = $data->whereDate('reimbursement.created_at','<=',$request->end);
                $bdc = $bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $allowance_bdc = $allowance_bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $simcard_bdc = $simcard_bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $flight_bdc = $flight_bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $rentalcar_bdc = $rentalcar_bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $hotel_bdc = $hotel_bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $toll_bdc = $toll_bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $gasoline_bdc = $gasoline_bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $taxi_bdc = $taxi_bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $train_bdc = $train_bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $tax_bdc = $tax_bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $others_bdc = $others_bdc->whereDate('reimbursement.created_at','<=',$request->end);
                $total_cash = $total_cash->whereDate('reimbursement.created_at','<=',$request->end);
                $allowance_cash = $allowance_cash->whereDate('reimbursement.created_at','<=',$request->end);
                $simcard_cash = $simcard_cash->whereDate('reimbursement.created_at','<=',$request->end);
                $flight_cash = $flight_cash->whereDate('reimbursement.created_at','<=',$request->end);
                $rentalcar_cash = $rentalcar_cash->whereDate('reimbursement.created_at','<=',$request->end);
                $hotel_cash = $hotel_cash->whereDate('reimbursement.created_at','<=',$request->end);
                $toll_cash = $toll_cash->whereDate('reimbursement.created_at','<=',$request->end);
                $gasoline_cash = $gasoline_cash->whereDate('reimbursement.created_at','<=',$request->end);
                $taxi_cash = $taxi_cash->whereDate('reimbursement.created_at','<=',$request->end);
                $train_cash = $train_cash->whereDate('reimbursement.created_at','<=',$request->end);
                $tax_cash = $tax_cash->whereDate('reimbursement.created_at','<=',$request->end);
                $others_cash = $others_cash->whereDate('reimbursement.created_at','<=',$request->end);
            }

            if(isset($request->status) && $request->status != "" && $request->status != "ALL") {
                $data = $data->where('reimbursement.status',$request->status);
                $bdc = $bdc->where('reimbursement.status',$request->status);
                $allowance_bdc = $allowance_bdc->where('reimbursement.status',$request->status);
                $simcard_bdc = $simcard_bdc->where('reimbursement.status',$request->status);
                $flight_bdc = $flight_bdc->where('reimbursement.status',$request->status);
                $rentalcar_bdc = $rentalcar_bdc->where('reimbursement.status',$request->status);
                $hotel_bdc = $hotel_bdc->where('reimbursement.status',$request->status);
                $toll_bdc = $toll_bdc->where('reimbursement.status',$request->status);
                $gasoline_bdc = $gasoline_bdc->where('reimbursement.status',$request->status);
                $taxi_bdc = $taxi_bdc->where('reimbursement.status',$request->status);
                $train_bdc = $train_bdc->where('reimbursement.status',$request->status);
                $tax_bdc = $tax_bdc->where('reimbursement.status',$request->status);
                $others_bdc = $others_bdc->where('reimbursement.status',$request->status);
                $total_cash = $total_cash->where('reimbursement.status',$request->status);
                $allowance_cash = $allowance_cash->where('reimbursement.status',$request->status);
                $simcard_cash = $simcard_cash->where('reimbursement.status',$request->status);
                $flight_cash = $flight_cash->where('reimbursement.status',$request->status);
                $rentalcar_cash = $rentalcar_cash->where('reimbursement.status',$request->status);
                $hotel_cash = $hotel_cash->where('reimbursement.status',$request->status);
                $toll_cash = $toll_cash->where('reimbursement.status',$request->status);
                $gasoline_cash = $gasoline_cash->where('reimbursement.status',$request->status);
                $taxi_cash = $taxi_cash->where('reimbursement.status',$request->status);
                $train_cash = $train_cash->where('reimbursement.status',$request->status);
                $tax_cash = $tax_cash->where('reimbursement.status',$request->status);
                $others_cash = $others_cash->where('reimbursement.status',$request->status);
            }

            if(isset($request->driver) && $request->driver != "" && $request->driver != "null") {
                $data = $data->where('reimbursement.id_user','=',$request->driver);
                $bdc = $bdc->where('reimbursement.id_user','=',$request->driver);
                $allowance_bdc = $allowance_bdc->where('reimbursement.id_user','=',$request->driver);
                $simcard_bdc = $simcard_bdc->where('reimbursement.id_user','=',$request->driver);
                $flight_bdc = $flight_bdc->where('reimbursement.id_user','=',$request->driver);
                $rentalcar_bdc = $rentalcar_bdc->where('reimbursement.id_user','=',$request->driver);
                $hotel_bdc = $hotel_bdc->where('reimbursement.id_user','=',$request->driver);
                $toll_bdc = $toll_bdc->where('reimbursement.id_user','=',$request->driver);
                $gasoline_bdc = $gasoline_bdc->where('reimbursement.id_user','=',$request->driver);
                $taxi_bdc = $taxi_bdc->where('reimbursement.id_user','=',$request->driver);
                $train_bdc = $train_bdc->where('reimbursement.id_user','=',$request->driver);
                $tax_bdc = $tax_bdc->where('reimbursement.id_user','=',$request->driver);
                $others_bdc = $others_bdc->where('reimbursement.id_user','=',$request->driver);
                $total_cash = $total_cash->where('reimbursement.id_user','=',$request->driver);
                $allowance_cash = $allowance_cash->where('reimbursement.id_user','=',$request->driver);
                $simcard_cash = $simcard_cash->where('reimbursement.id_user','=',$request->driver);
                $flight_cash = $flight_cash->where('reimbursement.id_user','=',$request->driver);
                $rentalcar_cash = $rentalcar_cash->where('reimbursement.id_user','=',$request->driver);
                $hotel_cash = $hotel_cash->where('reimbursement.id_user','=',$request->driver);
                $toll_cash = $toll_cash->where('reimbursement.id_user','=',$request->driver);
                $gasoline_cash = $gasoline_cash->where('reimbursement.id_user','=',$request->driver);
                $taxi_cash = $taxi_cash->where('reimbursement.id_user','=',$request->driver);
                $train_cash = $train_cash->where('reimbursement.id_user','=',$request->driver);
                $tax_cash = $tax_cash->where('reimbursement.id_user','=',$request->driver);
                $others_cash = $others_cash->where('reimbursement.id_user','=',$request->driver);
            }
            
            if(auth()->user()->jabatan == 'karyawan') {
                $data = $data->where('reimbursement.id_user', auth()->user()->id);
                $bdc = $bdc->where('reimbursement.id_user', auth()->user()->id);
                $allowance_bdc = $allowance_bdc->where('reimbursement.id_user', auth()->user()->id);
                $simcard_bdc = $simcard_bdc->where('reimbursement.id_user', auth()->user()->id);
                $flight_bdc = $flight_bdc->where('reimbursement.id_user', auth()->user()->id);
                $rentalcar_bdc = $rentalcar_bdc->where('reimbursement.id_user', auth()->user()->id);
                $hotel_bdc = $hotel_bdc->where('reimbursement.id_user', auth()->user()->id);
                $toll_bdc = $toll_bdc->where('reimbursement.id_user', auth()->user()->id);
                $gasoline_bdc = $gasoline_bdc->where('reimbursement.id_user', auth()->user()->id);
                $taxi_bdc = $taxi_bdc->where('reimbursement.id_user', auth()->user()->id);
                $train_bdc = $train_bdc->where('reimbursement.id_user', auth()->user()->id);
                $tax_bdc = $tax_bdc->where('reimbursement.id_user', auth()->user()->id);
                $others_bdc = $others_bdc->where('reimbursement.id_user', auth()->user()->id);
                $total_cash = $total_cash->where('reimbursement.id_user', auth()->user()->id);
                $allowance_cash = $allowance_cash->where('reimbursement.id_user', auth()->user()->id);
                $simcard_cash = $simcard_cash->where('reimbursement.id_user', auth()->user()->id);
                $flight_cash = $flight_cash->where('reimbursement.id_user', auth()->user()->id);
                $rentalcar_cash = $rentalcar_cash->where('reimbursement.id_user', auth()->user()->id);
                $hotel_cash = $hotel_cash->where('reimbursement.id_user', auth()->user()->id);
                $toll_cash = $toll_cash->where('reimbursement.id_user', auth()->user()->id);
                $gasoline_cash = $gasoline_cash->where('reimbursement.id_user', auth()->user()->id);
                $taxi_cash = $taxi_cash->where('reimbursement.id_user', auth()->user()->id);
                $train_cash = $train_cash->where('reimbursement.id_user', auth()->user()->id);
                $tax_cash = $tax_cash->where('reimbursement.id_user', auth()->user()->id);
                $others_cash = $others_cash->where('reimbursement.id_user', auth()->user()->id);
            }
        }
      
        $printedRows = $data->get();
        if ($printedRows->count() === 0) {
            echo "Data not found. Please make sure the <strong>search button has been clicked first</strong>.";
        } else {
            foreach ($printedRows as $printedRow) {
                $this->repairTripRatesFromStoredAllowances((int) $printedRow->id);
                $this->recomputeAllTravelDayTotalsForReimbursement((int) $printedRow->id);
            }
            $printedRows = $data->get();

            $period = $this->travelPrintPeriodLabels($request, $printedRows);

            $driverRaw = $request->input('driver');
            $driverId = null;
            if ($driverRaw !== null && trim((string) $driverRaw) !== '' && strtolower(trim((string) $driverRaw)) !== 'null') {
                $driverId = (int) $driverRaw;
            }
            $printUser = $driverId > 0 ? User::find($driverId) : null;
            if (!$printUser && $printedRows->isNotEmpty()) {
                $printUser = User::find($printedRows->first()->id_user);
            }

            return view('print.travel-reimbursement', [
              'start_date' => $period['start_date'],
              'end_date' => $period['end_date'],
              'datas' => $printedRows,
              'head_dept' => $head_dept,
              'user' => $printUser,
              'bdc' => $bdc->get()['0']->total,
              'allowance_bdc' => $allowance_bdc->get()['0']->total,
              'simcard_bdc' => $simcard_bdc->get()['0']->total,
              'flight_bdc' => $flight_bdc->get()['0']->total,
              'rentalcar_bdc' => $rentalcar_bdc->get()['0']->total,
              'hotel_bdc' => $hotel_bdc->get()['0']->total,
              'toll_bdc' => $toll_bdc->get()['0']->total,
              'gasoline_bdc' => $gasoline_bdc->get()['0']->total,
              'taxi_bdc' => $taxi_bdc->get()['0']->total,
              'train_bdc' => $train_bdc->get()['0']->total,
              'tax_bdc' => $tax_bdc->get()['0']->total,
              'others_bdc' => $others_bdc->get()['0']->total,
              'total_cash' => $total_cash->get()['0']->total,
              'allowance_cash' => $allowance_cash->get()['0']->total,
              'simcard_cash' => $simcard_cash->get()['0']->total,
              'flight_cash' => $flight_cash->get()['0']->total,
              'rentalcar_cash' => $rentalcar_cash->get()['0']->total,
              'hotel_cash' => $hotel_cash->get()['0']->total,
              'toll_cash' => $toll_cash->get()['0']->total,
              'gasoline_cash' => $gasoline_cash->get()['0']->total,
              'taxi_cash' => $taxi_cash->get()['0']->total,
              'train_cash' => $train_cash->get()['0']->total,
              'tax_cash' => $tax_cash->get()['0']->total,
              'others_cash' => $others_cash->get()['0']->total

          ]);
          
        }
    }
    
    public function getCurrency($id, $cur)
    {
        $cur = strtoupper($cur);
        $row = TravelTripRate::where('reimbursement_id', $id)->where('currency', $cur)->first();
        if (!$row) {
            return response()->json(['message' => 'Kurs tidak ditemukan untuk ' . $cur], 404);
        }

        return response()->json(['data' => $row->rate]);
    }
    
    public function getTripType($id)
    {
        $data  = DB::select( DB::raw("SELECT allowance,type,currency FROM travel_trip_types WHERE id='$id'"));
        return response()->json(['data' => $data]);
    }
    
    public function getTripTypeOverseas($id)
    {
        $data  = DB::select( DB::raw("SELECT rate FROM travel_trip_types WHERE id='$id'"))['0']->rate;
        return response()->json(['data' => $data]);
    }
    
    public function getTravelTripRates($id)
    {
        $data  = DB::select( DB::raw("SELECT rate FROM travel_trip_rates WHERE reimbursement_id='$id' AND currency='USD'"))['0']->rate;
        return response()->json(['data' => $data]);
    }

    public function destroy($id)
    {
        $data = Reimbursement::where('id', $id)
            ->where('reimbursement_type', 2)
            ->first();

        if (!$data) {
            return redirect()->back()->withErrors(['Data reimbursement travel tidak ditemukan']);
        }

        $isOwner = (int) $data->id_user === (int) auth()->id();
        $isSuperadmin = in_array(auth()->user()->jabatan, ['superadmin', 'admin'], true);
        if (!$isOwner && !$isSuperadmin) {
            return redirect()->back()->withErrors(['Anda tidak memiliki akses untuk menghapus data ini']);
        }

        if (!in_array((int) $data->status, [0, 10], true)) {
            return redirect()->back()->withErrors(['Hanya pengajuan dengan status pending atau draft yang dapat dihapus']);
        }

        DB::beginTransaction();
        try {
            ActivityLogger::log(
                'reimbursement-travel',
                'delete',
                'Reimbursement travel dihapus',
                $data->no_reimbursement,
                'reimbursement',
                $data->id,
                ['status' => $data->status]
            );
            ReimbursementTravelDetail::where('reimbursement_id', $id)->delete();
            ReimbursementTravel::where('reimbursement_id', $id)->delete();
            TravelTripRate::where('reimbursement_id', $id)->delete();
            $data->delete();
            DB::commit();

            return redirect('reimbursement-travel')->with(['success' => 'Pengajuan berhasil dihapus']);
        } catch (\Throwable $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['Gagal menghapus pengajuan: ' . $e->getMessage()]);
        }
    }

    public function approveMultiple($id)
    {
        //if (auth()->user()->jabatan=='Direktur Operasional') {
        //    $status = 1;
        //} else if (auth()->user()->jabatan=='Finance') {
        //    $status = 2;
        //} else {
        //    $status = 3;
        //}
        //$idsArray = array_map('intval', explode(',', $id));
        //Reimbursement::whereIn('id', $idsArray)->update(['status' => $status]);
      
      	$idsArray = array_map('intval', explode(',', $id));
      	$user = auth()->user();
        $jab = $user->jabatan;
        $isSuperadmin = in_array($jab, ['superadmin', 'admin'], true);

        $rows = Reimbursement::whereIn('id', $idsArray)->get();
        if ($rows->isEmpty()) {
            return response()->json(['message' => 'Tidak ada data'], 422);
        }
        if ($rows->pluck('status')->unique()->count() !== 1) {
            return response()->json(['message' => 'Pilih klaim dengan status yang sama.'], 422);
        }
        $bulkStatus = (int) $rows->first()->status;
        $status = $bulkStatus;

        $canBulk = ($bulkStatus === 0 && ($jab === 'Direktur Operasional' || $isSuperadmin))
            || ($bulkStatus === 1 && ($jab === 'Finance' || $jab === 'HR' || $jab === 'HR GA' || $isSuperadmin))
            || ($bulkStatus === 2 && ($jab === 'Finance Supervisor' || $jab === 'Owner' || $isSuperadmin))
            || ($bulkStatus === 11 && ($jab === 'Finance Manager' || $jab === 'Owner' || $isSuperadmin))
            || ($bulkStatus === 3 && ($jab === 'Owner' || $isSuperadmin));
        if (!$canBulk) {
            return response()->json(['message' => 'Tidak dapat approve bulk untuk peran atau status ini.'], 422);
        }

        $ownClaimIds = $rows->where('id_user', (int) $user->id)->pluck('id')->values()->all();
        if ($ownClaimIds !== [] && !$isSuperadmin) {
            return response()->json([
                'message' => 'Tidak dapat approve bulk untuk pengajuan Anda sendiri. Hapus dari pilihan: ' . implode(', ', $ownClaimIds),
            ], 422);
        }

        if ($bulkStatus === 0 && $jab === 'Direktur Operasional') {
            $unauthorizedIds = $rows
                ->filter(function ($row) use ($user) {
                    return !$user->isHeadDeptApproverForSubmitter((int) $row->id_user);
                })
                ->pluck('id')
                ->values()
                ->all();
            if ($unauthorizedIds !== []) {
                return response()->json([
                    'message' => 'Beberapa pengajuan bukan anak buah Anda. Hapus dari pilihan: ' . implode(', ', $unauthorizedIds),
                ], 422);
            }
        }

      	if ($bulkStatus === 0 && ($jab === 'Direktur Operasional' || $isSuperadmin)) {
            $status = 1;
            Reimbursement::whereIn('id', $idsArray)->where('status', 0)->update(['status' => $status, 'mengetahui_op' => $user->name]);
        } else if ($bulkStatus === 1 && ($jab === 'Finance' || $jab === 'HR' || $jab === 'HR GA' || $isSuperadmin)) {
            $status = 2;
            Reimbursement::whereIn('id', $idsArray)->where('status', 1)->update(['status' => $status, 'mengetahui_finance' => $user->name]);
        } else if ($bulkStatus === 2 && $jab === 'Finance Supervisor') {
            $status = 11;
            Reimbursement::whereIn('id', $idsArray)->where('status', 2)->update([
                'status' => $status,
                'menyetujui_finance_supervisor' => $user->name,
            ]);
        } else if ($bulkStatus === 2 && ($jab === 'Owner' || $isSuperadmin)) {
            $status = 3;
            Reimbursement::whereIn('id', $idsArray)->where('status', 2)->update(['status' => $status, 'mengetahui_owner' => $user->name]);
        } else if ($bulkStatus === 11 && ($jab === 'Finance Manager' || $jab === 'Owner' || $isSuperadmin)) {
            $status = 3;
            Reimbursement::whereIn('id', $idsArray)->where('status', 11)->update(['status' => $status, 'mengetahui_owner' => $user->name]);
        } else if ($bulkStatus === 3 && ($jab === 'Owner' || $isSuperadmin)) {
            $status = 3;
            Reimbursement::whereIn('id', $idsArray)->where('status', 3)->update(['status' => $status, 'mengetahui_owner' => $user->name]);
        }
        ActivityLogger::log(
            'reimbursement-travel',
            'approve_multiple',
            'Reimbursement travel disetujui secara massal',
            null,
            'reimbursement',
            null,
            ['ids' => $idsArray, 'status' => $status]
        );
        
        // Ambil id_user dari tabel pengajuan
        $userIds = Reimbursement::whereIn('id', $idsArray)->pluck('id_user')->toArray();

        $reimbursement = Reimbursement::whereIn('id', $idsArray)->get(['id', 'id_user', 'no_reimbursement', 'nominal_pengajuan', 'created_by']);

        foreach ($reimbursement as $row) {
            // Ambil nomor HP user berdasarkan id_user
            $user = User::where('id', $row->id_user)->first(['phoneNumber']);

            if ($user && $user->phoneNumber) {
                if ($bulkStatus === 0 && ($jab === 'Direktur Operasional' || $isSuperadmin)) {
                    $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($user->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $row->created_by .
                            "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                            $row->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($row->nominal_pengajuan, 0, ',', '.') .
                            "* telah diterima oleh *" .
                            auth()->user()->name  .
                            " (Head Department)* .\n\nSaat ini sedang menunggu Proses Verifikasi oleh HR GA.\n\nTerima kasih.
                               \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-travel/' . $row->id),
                    ])
                    ->post();

                    $hr_ga = DB::select(DB::raw("SELECT * FROM users WHERE jabatan='Finance'"));

                    foreach($hr_ga as $hr) {

                        $curl = \Curl::to('https://api.fonnte.com/send')
                            ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                            ->withData([
                                'target' => FonnteMessenger::normalizePhone($hr->phoneNumber),
                                'message' =>
                                    "Hai *" .
                                    $hr->name .
                                    "*,\n\nPengajuan reimbursement nama *".$row->created_by."* dengan nomor *" .
                                    $row->no_reimbursement .
                                    "* sebesar *Rp " .
                                    number_format($row->nominal_pengajuan, 0, ',', '.') .
                                    "* telah diterima oleh Head Department.\n\nSaat ini sedang menunggu Proses Verifikasi Anda.\n\nTerima kasih.
                                     \n\nKlik untuk melihat detail pengajuan : " .
                                    url('/reimbursement-travel/' . $row->id),
                            ])
                            ->post();
                    }
                } 

                if ($bulkStatus === 1 && ($jab === 'Finance' || $jab === 'HR' || $jab === 'HR GA' || $isSuperadmin)) {
                    $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($user->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $row->created_by .
                            "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                            $row->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($row->nominal_pengajuan, 0, ',', '.') .
                            "* telah diterima oleh *" .
                            auth()->user()->name .
                            " (HR GA)* .\n\nSaat ini sedang menunggu Proses Verifikasi oleh Finance Supervisor.\n\nTerima kasih.
                               \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-travel/' . $row->id),
                    ])
                    ->post();

                    $financeSupervisors = DB::select(DB::raw("SELECT * FROM users WHERE jabatan='Finance Supervisor'"));

                    foreach ($financeSupervisors as $fn) {

                        $curl = \Curl::to('https://api.fonnte.com/send')
                            ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                            ->withData([
                                'target' => FonnteMessenger::normalizePhone($fn->phoneNumber),
                                'message' =>
                                    "Hai *" .
                                    $fn->name .
                                    "*,\n\nPengajuan reimbursement nama *".$row->created_by."* dengan nomor *" .
                                    $row->no_reimbursement .
                                    "* sebesar *Rp " .
                                    number_format($row->nominal_pengajuan, 0, ',', '.') .
                                    "* telah diterima oleh HR GA.\n\nSaat ini sedang menunggu Proses Verifikasi Anda (Finance Supervisor).\n\nTerima kasih.
                                     \n\nKlik untuk melihat detail pengajuan : " .
                                    url('/reimbursement-travel/' . $row->id),
                            ])
                            ->post();

                    }
                }

                if ($bulkStatus === 2 && $jab === 'Finance Supervisor') {
                    $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($user->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $row->created_by .
                            "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                            $row->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($row->nominal_pengajuan, 0, ',', '.') .
                            "* telah disetujui Finance Supervisor.\n\nMenunggu verifikasi Finance Manager untuk proses settlement.\n\nTerima kasih.
                    \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-travel/' . $row->id),
                    ])
                    ->post();

                    $fmUsers = User::financeManagerNotificationRecipients();
                    foreach ($fmUsers as $fn) {
                        if (empty($fn->phoneNumber)) {
                            continue;
                        }
                        $curl = \Curl::to('https://api.fonnte.com/send')
                            ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                            ->withData([
                                'target' => FonnteMessenger::normalizePhone($fn->phoneNumber),
                                'message' =>
                                    "Hai *" .
                                    $fn->name .
                                    "*,\n\nPengajuan reimbursement nama *".$row->created_by."* dengan nomor *" .
                                    $row->no_reimbursement .
                                    "* sebesar *Rp " .
                                    number_format($row->nominal_pengajuan, 0, ',', '.') .
                                    "* telah disetujui Finance Supervisor.\n\nMenunggu verifikasi Anda.\n\nTerima kasih.
                                     \n\nKlik untuk melihat detail pengajuan : " .
                                    url('/reimbursement-travel/' . $row->id),
                            ])
                            ->post();
                    }
                }

                if (($bulkStatus === 2 && ($jab === 'Owner' || $isSuperadmin)) || ($bulkStatus === 11 && ($jab === 'Finance Manager' || $jab === 'Owner' || $isSuperadmin)) || ($bulkStatus === 3 && ($jab === 'Owner' || $isSuperadmin))) {
                    $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($user->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $row->created_by .
                            "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                            $row->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($row->nominal_pengajuan, 0, ',', '.') .
                            "* telah disetujui oleh *" .
                            auth()->user()->name .
                            " (Finance)*.\n\nSaat ini sedang menunggu Proses Pencairan oleh Finance.\n\nTerima kasih.
                    \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-travel/' . $row->id),
                    ])
                    ->post();

                    $finance = DB::select(DB::raw("SELECT * FROM users WHERE jabatan='Owner'"));

                    foreach($finance as $fn) {

                        $curl = \Curl::to('https://api.fonnte.com/send')
                            ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                            ->withData([
                                'target' => FonnteMessenger::normalizePhone($fn->phoneNumber),
                                'message' =>
                                    "Hai *" .
                                    $fn->name .
                                    "*,\n\nPengajuan reimbursement nama *".$row->created_by."* dengan nomor *" .
                                    $row->no_reimbursement .
                                    "* sebesar *Rp " .
                                    number_format($row->nominal_pengajuan, 0, ',', '.') .
                                    "* telah disetujui oleh Finance.\n\nSilahkan lakukan proses Pencairan\n\nTerima kasih.
                                     \n\nKlik untuk melihat detail pengajuan : " .
                                    url('/reimbursement-travel/' . $row->id),
                            ])
                            ->post();

                    }
                } 
            }
        }

        return response()->json(['message' => 'Status updated & WA sent']);

    }
  
    public function storeItem(Request $request)
    {
        DB::beginTransaction();
        $id_max  = DB::select( DB::raw("SELECT max(id) AS id FROM reimbursement"))['0']->id + 1;
        if (isset($_POST['save'])) {
            $status = 0;
            $notif = 'Reimbursement Successfully Submitted';
        } else if (isset($_POST['save_draft'])) {
            $status = 10; // DRAFT
            $notif = 'redirect';
        } else if (isset($_POST['save_item'])) {
            $status = 10;
            $notif = 'redirect';
        }
        try {
            $total = 0;
            foreach ($request->reimburse as $key => $value) {
                $total += (int) round($this->normalizeTravelMoneyValue($value['total'] ?? ''));
            }            

            $id_reimb =  Request::segment(3);
            
            // foreach ($request->rates as $key => $value) {
            //     TravelTripRate::create([
            //         'reimbursement_id' => $id_reimb,
            //         'currency' => $value['code'],
            //         'rate' => str_replace(".", "", $value['rate']),
            //     ]);
            // }
            foreach ($request->reimburse as $key => $value) {
                $payload = [
                    'reimbursement_id' => $id_reimb,
                    'date' => $value['date'],
                    'purpose' => $value['purpose'],
                    'trip_type_id' => $this->normalizeTripTypeId($value['trip_type_id'] ?? null),
                    'hotel_condition_id' => $value['hotel_condition_id'],
                    'start_time' => $value['start_time'],
                    'end_time' => $value['end_time'],
                    'allowance' => $this->normalizeTravelMoneyValue($value['allowance'] ?? ''),
                    'total' => $this->normalizeTravelMoneyValue($value['total'] ?? ''),
                ];

                $dt = ReimbursementTravel::create($payload);
                foreach ($value['detail'] as $k => $v) {
                    if (isset($v['cost_type_id'])) {
                        
                    $payloadDetail = [
                        'reimbursement_travel_id' => $dt->id,
                        'destination' => $v['destination'],
                        'remarks' => $v['remarks'] ?? null,
                        'payment_type' => $v['payment_type'] ?? '',
                        'cost_type_id' => $v['cost_type_id'],
                        'currency' => !empty($v['currency']) ? strtoupper(trim((string) $v['currency'])) : 'IDR',
                        'amount' => $this->normalizeTravelAmountValue($v['amount'] ?? ''),
                        'idr_rate' => $this->normalizeTravelMoneyValue($v['idr_rate'] ?? ''),
                        'tax' => $this->normalizeTravelMoneyValue($v['tax'] ?? '0'),
                    ];
                    $uploadFiles = [];
                    $proofFile = $request->file('reimburse.'.$key.'.detail.'.$k.'.proof');
                    if ($proofFile instanceof UploadedFile) {
                        $uploadFiles[] = $proofFile;
                    }
                    $mainFile = $request->file('reimburse.'.$key.'.detail.'.$k.'.file');
                    if ($mainFile instanceof UploadedFile) {
                        $uploadFiles[] = $mainFile;
                    }

                    if (!empty($uploadFiles)) {
                        $firstStored = $this->storeTravelEvidenceFile($uploadFiles[0]);
                        if ($firstStored !== '') {
                            $payloadDetail['evidence'] = $firstStored;
                        }
                    }
                    $da = ReimbursementTravelDetail::create($payloadDetail);

                    if (!empty($uploadFiles)) {
                        $this->appendUploadedAttachments(
                            (int) $id_reimb,
                            'travel',
                            'reimbursement_travel_details',
                            (int) $da->id,
                            $uploadFiles
                        );
                    }
                    }
                }
            }

            $id_main = DB::select( DB::raw("SELECT max(id) as id_main FROM reimbursement"))['0']->id_main;
            $id_max = DB::select( DB::raw("SELECT max(id) as id_max FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->id_max;
            $travel_type = DB::select( DB::raw("SELECT travel_type FROM reimbursement WHERE id='$id_main'"))['0']->travel_type;

            if ($travel_type=='Domestic') {
                $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
            } else {
                // $allowance_ = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;
                // $rate = DB::select( DB::raw("SELECT rate FROM travel_trip_rates WHERE reimbursement_id='$id_main' AND currency='USD'"))['0']->rate;
                // $allowance = $allowance_ * $rate; 
                $allowance = DB::select( DB::raw("SELECT sum(allowance) AS total FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->total;

            }


            $total_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='BDC'"))['0']->total;
            $allowance_bdc = 0;
            $simcard_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='BDC' AND cost_type_id = 8"))['0']->total;
            $flight_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='BDC' AND cost_type_id = 4"))['0']->total;
            $rentalcar_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='BDC' AND cost_type_id = 3"))['0']->total;
            $hotel_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='BDC' AND cost_type_id = 1"))['0']->total;
            $toll_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='BDC' AND cost_type_id = 5"))['0']->total;
            $gasoline_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='BDC' AND cost_type_id = 7"))['0']->total;
            $taxi_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='BDC' AND cost_type_id = 2"))['0']->total;
            $train_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='BDC' AND cost_type_id = 6"))['0']->total;
            $tax_bdc  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='BDC'"))['0']->total;
            $others_bdc  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='BDC' AND cost_type_id = 9"))['0']->total;

            $total_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='Cash'"))['0']->total;
            $allowance_cash = $allowance;
            $simcard_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='Cash' AND cost_type_id = 8"))['0']->total;
            $flight_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='Cash' AND cost_type_id = 4"))['0']->total;
            $rentalcar_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='Cash' AND cost_type_id = 3"))['0']->total;
            $hotel_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='Cash' AND cost_type_id = 1"))['0']->total;
            $toll_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='Cash' AND cost_type_id = 5"))['0']->total;
            $gasoline_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='Cash' AND cost_type_id = 7"))['0']->total;
            $taxi_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='Cash' AND cost_type_id = 2"))['0']->total;
            $train_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='Cash' AND cost_type_id = 6"))['0']->total;
            $tax_cash  = DB::select( DB::raw("SELECT sum(tax) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='Cash'"))['0']->total;
            $others_cash  = DB::select( DB::raw("SELECT sum(idr_rate) AS total FROM reimbursement_travel_details WHERE reimbursement_id='$id_max' AND payment_type='Cash' AND cost_type_id = 9"))['0']->total;

            $form_data = array(
                'total_bdc'        =>  $total_bdc ?? 0,
                'allowance_bdc'        =>  $allowance_bdc,
                'simcard_bdc'        =>  $simcard_bdc ?? 0,
                'flight_bdc'        =>  $flight_bdc ?? 0,
                'rentalcar_bdc'        =>  $rentalcar_bdc ?? 0,
                'hotel_bdc'        =>  $hotel_bdc ?? 0,
                'toll_bdc'        =>  $toll_bdc ?? 0,
                'gasoline_bdc'        =>  $gasoline_bdc ?? 0,
                'taxi_bdc'        =>  $taxi_bdc ?? 0,
                'train_bdc'        =>  $train_bdc ?? 0,
                'tax_bdc'        =>  $tax_bdc ?? 0,
                'others_bdc'        =>  $others_bdc ?? 0,
                'total_cash'        =>  $total_cash ?? 0,
                'allowance_cash'        =>  $allowance_cash,
                'simcard_cash'        =>  $simcard_cash ?? 0,
                'flight_cash'        =>  $flight_cash ?? 0,
                'rentalcar_cash'        =>  $rentalcar_cash ?? 0,
                'hotel_cash'        =>  $hotel_cash ?? 0,
                'toll_cash'        =>  $toll_cash ?? 0,
                'gasoline_cash'        =>  $gasoline_cash ?? 0,
                'taxi_cash'        =>  $taxi_cash ?? 0,
                'train_cash'        =>  $train_cash ?? 0,
                'tax_cash'        =>  $tax_cash ?? 0,
                'others_cash'        =>  $others_cash ?? 0,
            ); 
        
            Reimbursement::whereId($id_main)->update($form_data);

            $user = \App\User::where('id', $id_reimb_user)->first();
            if ($status != 10) {
                $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($user->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $user->name .
                            "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                            $data->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($data->nominal_pengajuan, 0, ',', '.') .
                            "* telah diterima.\n\nSaat ini sedang menunggu Proses Verifikasi oleh Head Department.\n\nTerima kasih.
                            \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-travel/' . $id_reimb),
                    ])->post();
                
                $id_approval  = $user->id_approval;
                $approval = DB::select(DB::raw("SELECT * FROM users WHERE id='$id_approval'"));

                if (!empty($approval)) {
                    $curl = \Curl::to('https://api.fonnte.com/send')
                        ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                        ->withData([
                            'target' => FonnteMessenger::normalizePhone($approval[0]->phoneNumber),
                            'message' =>
                                "Hai *" .
                                $approval[0]->name .
                                "*,\n\nPengajuan reimbursement nama *".$user->name."* dengan nomor *" .
                                $data->no_reimbursement .
                                "* sebesar *Rp " .
                                number_format($data->nominal_pengajuan, 0, ',', '.') .
                                "* telah diajukan kembali.\n\nSaat ini sedang menunggu Proses *Verifikasi Anda*.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
                                url('/reimbursement-travel/' . $id_reimb),
                        ])->post();
                }
            }

            DB::commit();

            $id_travel = DB::select(DB::raw("SELECT id FROM reimbursement_travel WHERE reimbursement_id='$id_main'"))['0']->id;

            if ($notif!='redirect') {
                return redirect()->route('reimbursement-travel.index')->with(['success' => $notif]);    
            } else {
                return redirect('reimbursement-travel/add-item/'.$id_main.'/');
            }

            

        } catch(\Exception $e) {
            // return var_dump($e);
            dd($e->getMessage() . " at line ". $e->getLine());
            DB::rollback();
            return redirect()->back()->withErrors(['Error '.$e->getMessage()]);

        } catch(\Throwable $e) {
            // return var_dump($e);
            dd($e->getMessage() . " at line ". $e->getLine());

            DB::rollback();
            return redirect()->back()->withErrors(['Error '.$e->getMessage()]);
        }
    }

    public function updateCurrency(Request $request)
    {
        $id_rate = (int) $request->id_rate;
        $currency = strtoupper(trim((string) $request->currency));
        $rate = $this->normalizeExchangeRateValue($request->rate);
        $reim_id = $request->reim_id;

        if ($currency === '') {
            return response()->json(['message' => 'Currency tidak boleh kosong.', 'id_rate' => 0], 422);
        }

        if ($currency === 'IDR') {
            $rate = '1.00';
        }

        if ($id_rate > 0) {
            $row = TravelTripRate::where('id', $id_rate)->where('reimbursement_id', $reim_id)->first();
            if (!$row) {
                return response()->json(['message' => 'Baris kurs tidak ditemukan.', 'id_rate' => 0], 404);
            }
            $row->update([
                'currency' => $currency,
                'rate' => $rate,
            ]);

            return response()->json(['message' => 'Data berhasil diupdate.', 'id_rate' => $row->id]);
        }

        // Baris baru (id_rate = 0): satu baris per mata uang per reimbursement — upsert agar UI tidak "gagal diam-diam"
        $existing = TravelTripRate::where('reimbursement_id', $reim_id)->where('currency', $currency)->first();
        if ($existing) {
            $existing->update(['rate' => $rate]);

            return response()->json(['message' => 'Data berhasil diupdate.', 'id_rate' => $existing->id]);
        }

        $created = TravelTripRate::create([
            'reimbursement_id' => $reim_id,
            'currency' => $currency,
            'rate' => $rate,
        ]);

        return response()->json(['message' => 'Data berhasil disimpan.', 'id_rate' => $created->id]);
    }

    public function getCurrencyOptions(Request $request)
    {
        $selected = strtoupper(trim((string) $request->selected));
        $reim_id = $request->reim_id;

        $codes = [];
        foreach (TravelTripRate::where('reimbursement_id', $reim_id)->get() as $item) {
            $code = strtoupper(trim((string) $item->currency));
            if ($code !== '') {
                $codes[$code] = true;
            }
        }

        $extra = trim((string) $request->input('currencies', ''));
        if ($extra !== '') {
            foreach (preg_split('/\s*,\s*/', $extra) as $part) {
                $code = strtoupper(trim($part));
                if ($code !== '') {
                    $codes[$code] = true;
                }
            }
        }

        $options = '<option value="">Pilih...</option>';
        foreach (array_keys($codes) as $code) {
            $sel = $code === $selected ? 'selected' : '';
            $options .= "<option value=\"{$code}\" {$sel}>{$code}</option>";
        }

        return response()->json(['options' => $options]);
    }

    public function deleteCurrencyOptions(Request $request)
    {
        $id_rate = (int) $request->id_rate;
        $currency = $request->currency;
        $rate = $this->normalizeExchangeRateValue($request->rate);
        $reim_id = $request->reim_id;

        if ($id_rate > 0) {
            $deletedById = TravelTripRate::where('id', $id_rate)
                ->where('reimbursement_id', $reim_id)
                ->delete();

            if ($deletedById) {
                return response()->json(['status' => 'success', 'message' => 'Data berhasil dihapus.']);
            }
        }

        // Cek dan hapus jika data ditemukan
        $deleted = TravelTripRate::where('reimbursement_id', $reim_id)
            ->where('currency', $currency)
            ->where('rate', $rate)
            ->delete();

        if ($deleted) {
            return response()->json(['status' => 'success', 'message' => 'Data berhasil dihapus.']);
        } else {
            return response()->json(['status' => 'error', 'message' => 'Data tidak ditemukan atau sudah dihapus.']);
        }
    }

}
