<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Reimbursement;
use App\ReimbursementDetail;
use App\ReimbursementDriver;
use App\ReimbursementAttachment;
use App\User;
use App\Master_project;
use App\Master_kelompok_kegiatan;
use App\Master_daftar_rencana;
use DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use App\Repositories\ApprovalReminderRepository;
use App\Support\ActivityLogger;
use App\Support\ApprovalRollback;
use App\Support\ApprovalStep;
use App\Support\ClaimAccess;
use App\Support\EvidenceUploadGuard;
use App\Support\FonnteMessenger;
use App\Support\JabatanClassifier;
use App\Support\ReimbursementDuplicateGuard;
use App\Support\ReimbursementWaMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class DriverReimbursementController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    private function sendDriverWhatsApp(?string $target, string $message, array $context = []): void
    {
        FonnteMessenger::send($target, $message, array_merge($context, ['channel' => 'reimbursement_driver']));
    }

    /**
     * Resolve metode_cash / kasbank display name without crashing when kode is missing from listkasbank.
     */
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
     * Find driver reimbursement by id or ticket number; never assume row exists.
     */
    private function findDriverReimbursement(string $id): ?Reimbursement
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }

        if (ctype_digit($id)) {
            $found = Reimbursement::where('reimbursement_type', 1)
                ->where('id', (int) $id)
                ->first();
            if ($found) {
                return $found;
            }
        }

        return Reimbursement::where('reimbursement_type', 1)
            ->where('no_reimbursement', $id)
            ->first();
    }

    /**
     * Placeholder detail row so blade templates that read $detail[0] do not crash.
     */
    private function emptyDriverDetailRow(): object
    {
        return (object) [
            'id' => '',
            'toll' => 0,
            'parking' => 0,
            'gasoline' => 0,
            'others' => 0,
            'subtotal' => 0,
            'payment_type' => '',
            'evidence' => '',
            'remark' => '',
        ];
    }

    /**
     * @param \Illuminate\Database\Eloquent\Builder $query
     */
    private function applyInquiryNoFilter($query, Request $request)
    {
        if (!$request->filled('inquiry_no')) {
            return $query;
        }

        $term = trim((string) $request->inquiry_no);
        if ($term === '') {
            return $query;
        }

        return $query->where(function ($q) use ($term) {
            $q->where('reimbursement.no_reimbursement', 'like', '%' . $term . '%');
            if (ctype_digit($term)) {
                $q->orWhere('reimbursement.id', (int) $term);
            }
        });
    }

    private function notifyDriverSubmission(Reimbursement $data, User $submitter, bool $resubmit = false): void
    {
        $detailUrl = url('/reimbursement-driver/' . $data->id);
        $submitterAction = $resubmit ? 'telah diajukan kembali' : 'telah diterima';
        $approverAction = $resubmit ? 'telah diajukan kembali' : 'telah diterima';

        $this->sendDriverWhatsApp($submitter->phoneNumber, (
            "Hai *" .
            $submitter->name .
            "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
            $data->no_reimbursement .
            "* sebesar *Rp " .
            number_format($data->nominal_pengajuan, 0, ',', '.') .
            "* {$submitterAction}.\n\nSaat ini sedang menunggu Proses Verifikasi oleh Head Department.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
            $detailUrl
        ), [
            'reimbursement_id' => $data->id,
            'no_reimbursement' => $data->no_reimbursement,
            'recipient_role' => 'submitter',
        ]);

        $approver = $submitter->id_approval ? User::find($submitter->id_approval) : null;
        if (!$approver || empty($approver->phoneNumber)) {
            Log::warning('Driver reimbursement approver WhatsApp skipped: approver or phone missing', [
                'reimbursement_id' => $data->id,
                'submitter_id' => $submitter->id,
                'id_approval' => $submitter->id_approval,
            ]);

            return;
        }

        $this->sendDriverWhatsApp($approver->phoneNumber, (
            "Hai *" .
            $approver->name .
            "*,\n\nPengajuan reimbursement nama *" . $submitter->name . "* dengan nomor *" .
            $data->no_reimbursement .
            "* sebesar *Rp " .
            number_format($data->nominal_pengajuan, 0, ',', '.') .
            "* {$approverAction}.\n\nSaat ini sedang menunggu Proses *Verifikasi Anda*.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
            $detailUrl
        ), [
            'reimbursement_id' => $data->id,
            'no_reimbursement' => $data->no_reimbursement,
            'recipient_role' => 'approver',
        ]);
    }

    public function notifyDriverHrGaApproved(Reimbursement $data, string $approverName): void
    {
        $detailUrl = url('/reimbursement-driver/' . $data->id);
        $submitter = User::find($data->id_user);
        $applicantName = $data->applicantDisplayName();

        if ($submitter && !empty($submitter->phoneNumber)) {
            $this->sendDriverWhatsApp($submitter->phoneNumber, (
                'Hai *' .
                ($data->created_by ?: $submitter->name) .
                "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                $data->no_reimbursement .
                '* sebesar *Rp ' .
                number_format($data->nominal_pengajuan, 0, ',', '.') .
                '* telah diterima oleh *' .
                $approverName .
                " (HR GA)* .\n\n" .
                ReimbursementWaMessage::waitingVerificationBy('Finance Supervisor') .
                "\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
                $detailUrl
            ), [
                'reimbursement_id' => $data->id,
                'no_reimbursement' => $data->no_reimbursement,
                'recipient_role' => 'submitter',
            ]);
        }

        foreach (User::where('jabatan', 'Finance Supervisor')->get() as $financeSupervisor) {
            if (empty($financeSupervisor->phoneNumber)) {
                continue;
            }

            $this->sendDriverWhatsApp($financeSupervisor->phoneNumber, (
                'Hai *' .
                $financeSupervisor->name .
                "*,\n\nPengajuan reimbursement nama *" .
                $applicantName .
                '* dengan nomor *' .
                $data->no_reimbursement .
                '* sebesar *Rp ' .
                number_format($data->nominal_pengajuan, 0, ',', '.') .
                "* telah diterima oleh HR GA.\n\n" .
                ReimbursementWaMessage::waitingYourVerification('Finance Supervisor') .
                "\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
                $detailUrl
            ), [
                'reimbursement_id' => $data->id,
                'no_reimbursement' => $data->no_reimbursement,
                'recipient_role' => 'finance_supervisor',
            ]);
        }
    }

    private function notifyDriverFinanceSupervisorApproved(Reimbursement $data): void
    {
        $detailUrl = url('/reimbursement-driver/' . $data->id);
        $submitter = User::find($data->id_user);

        if ($submitter && !empty($submitter->phoneNumber)) {
            $this->sendDriverWhatsApp($submitter->phoneNumber, (
                "Hai *" .
                ($data->created_by ?: $submitter->name) .
                "*,\n\nPengajuan reimbursement Anda dengan nomor *" .
                $data->no_reimbursement .
                "* sebesar *Rp " .
                number_format($data->nominal_pengajuan, 0, ',', '.') .
                "* telah disetujui Finance Supervisor.\n\nMenunggu verifikasi Finance Manager untuk proses settlement.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
                $detailUrl
            ), [
                'reimbursement_id' => $data->id,
                'no_reimbursement' => $data->no_reimbursement,
                'recipient_role' => 'submitter',
            ]);
        }

        foreach (User::financeManagerNotificationRecipients() as $approver) {
            $this->sendDriverWhatsApp($approver->phoneNumber, (
                "Hai *" .
                $approver->name .
                "*,\n\nPengajuan reimbursement nama *" . ($data->created_by ?: ($submitter ? $submitter->name : '-')) . "* dengan nomor *" .
                $data->no_reimbursement .
                "* sebesar *Rp " .
                number_format($data->nominal_pengajuan, 0, ',', '.') .
                "* telah disetujui Finance Supervisor.\n\nMenunggu verifikasi Anda.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " .
                $detailUrl
            ), [
                'reimbursement_id' => $data->id,
                'no_reimbursement' => $data->no_reimbursement,
                'recipient_role' => 'finance_manager',
            ]);
        }
    }

    private function queueDriverApprovalReminder(Reimbursement $data): void
    {
        if ((int) $data->status !== 0) {
            return;
        }

        try {
            app(ApprovalReminderRepository::class)->upsertFromReimbursement($data);
        } catch (\Throwable $e) {
            Log::error('Driver reimbursement approval reminder upsert failed', [
                'reimbursement_id' => $data->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function attachmentTableReady(): bool
    {
        return Schema::hasTable('reimbursement_attachments');
    }

    private function storeAttachmentFile(?UploadedFile $file): string
    {
        if (!$file) {
            return '';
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

    private function getDriverRowUploadedFiles(Request $request, int $index): array
    {
        $files = [];
        $seen = [];
        $appendFile = static function ($candidate) use (&$files, &$seen): void {
            if (!$candidate instanceof UploadedFile) {
                return;
            }
            $objectId = spl_object_id($candidate);
            if (isset($seen[$objectId])) {
                return;
            }
            $seen[$objectId] = true;
            $files[] = $candidate;
        };

        $appendFile(data_get($request->file('file'), $index));
        $appendFile(data_get($request->file('proof'), $index));

        $batch = data_get($request->file('attachments'), $index);
        if ($batch instanceof UploadedFile) {
            $appendFile($batch);
        } elseif (is_array($batch)) {
            foreach ($batch as $bf) {
                $appendFile($bf);
            }
        }

        return $files;
    }

    /**
     * Driver's "No. Invoice/Receipt" stays plain manual input unless an
     * admin has switched it on via the "Pengaturan Fitur" toggle
     * (App\AppSetting::isDriverOcrCheckEnabled()) -- when off, this is a
     * passthrough that changes nothing from today's behavior. When on, it
     * mirrors Travel/Entertainment's per-row flow: OCR the row's uploaded
     * receipt(s), carry forward / backfill when nothing fresh was uploaded,
     * then hard-block on a real duplicate.
     */
    private function resolveDriverRowInvoiceNumber(Request $request, int $rowIndex, ?int $oldDetailId, ?string $manualInvoice, int $subtotal): string
    {
        if (!\App\AppSetting::isDriverOcrCheckEnabled()) {
            return \App\Support\DuplicateInvoiceChecker::normalizeNumber($manualInvoice ?? '');
        }

        $extractedInvoice = $this->carryForwardInvoiceNumber(
            $this->extractReceiptInvoiceNumber($this->getDriverRowUploadedFiles($request, $rowIndex)),
            $oldDetailId
        );
        $this->guardAgainstDuplicateRowInvoice(
            $extractedInvoice,
            (string) $request->date,
            $subtotal
        );

        return $extractedInvoice;
    }

    /**
     * @param UploadedFile[] $files
     * @return string first non-empty OCR-extracted No. Invoice/Receipt
     *   among the given files (normalized), or '' if OCR read none.
     */
    private function extractReceiptInvoiceNumber(array $files): string
    {
        $verifier = new \App\Support\ReceiptOcrVerifier();
        $extractedInvoice = '';
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }
            $result = $verifier->read($file);
            if ($extractedInvoice === '' && !empty($result['extracted_no_invoice'])) {
                $extractedInvoice = \App\Support\DuplicateInvoiceChecker::normalizeNumber($result['extracted_no_invoice']);
            }
        }

        return $extractedInvoice;
    }

    /**
     * Falls back to the previous save's stored invoice number when this save
     * carries no fresh OCR read (e.g. the row's attachment was kept as-is),
     * then to a one-time OCR backfill if even that's blank (evidence never
     * checked before) -- otherwise resaving a row without touching its
     * receipt would silently wipe out an already-verified invoice number.
     */
    private function carryForwardInvoiceNumber(string $extractedInvoice, ?int $oldDetailId): string
    {
        if ($extractedInvoice !== '' || !$oldDetailId) {
            return $extractedInvoice;
        }

        $stored = \App\Support\DuplicateInvoiceChecker::normalizeNumber(
            (string) (DB::table('reimbursement_driver')->where('id', $oldDetailId)->value('no_invoice') ?? '')
        );
        if ($stored !== '') {
            return $stored;
        }

        return (new \App\Support\ReceiptOcrVerifier())->backfillUncheckedAttachment('reimbursement_driver', $oldDetailId);
    }

    /**
     * Hard block on saving a cost-line row whose OCR-extracted No.
     * Invoice/Receipt number is already used elsewhere. Skips silently when
     * OCR couldn't read a number (blank never blocks). A row that keeps its
     * stored number is checked too: a draft or a rejected claim does not
     * reserve its receipt, so another claim may have used it since. The row's
     * own old copy never matches -- it is already status 0 at this point.
     *
     * Checked by (invoice, submission date, nominal/subtotal) rather than
     * invoice number alone -- a duplicate is only flagged when tanggal + No
     * Invoice + Nominal ALL match (business decision, Sep 2026). See
     * ReimbursementDuplicateGuard::invoiceLineAlreadyUsed().
     */
    private function guardAgainstDuplicateRowInvoice(string $normalizedInvoice, string $date, int $amount): void
    {
        if ($normalizedInvoice === '') {
            return;
        }

        $invoiceError = \App\Support\ReimbursementDuplicateGuard::rejectionMessageForInvoiceLine(
            $normalizedInvoice,
            $date,
            $amount
        );
        if ($invoiceError) {
            throw ValidationException::withMessages(['evidence' => [$invoiceError]]);
        }
    }

    private function ensureDriverLegacyAttachment(int $reimbursementId, int $detailId, string $legacyEvidence): void
    {
        if (!$this->attachmentTableReady()) {
            return;
        }
        $legacyEvidence = trim($legacyEvidence);
        if ($detailId <= 0 || $legacyEvidence === '') {
            return;
        }

        $exists = ReimbursementAttachment::where('detail_type', 'reimbursement_driver')
            ->where('detail_id', $detailId)
            ->where('file_name', $legacyEvidence)
            ->exists();
        if ($exists) {
            return;
        }

        ReimbursementAttachment::create([
            'reimbursement_id' => $reimbursementId,
            'module' => 'driver',
            'detail_type' => 'reimbursement_driver',
            'detail_id' => $detailId,
            'file_name' => $legacyEvidence,
            'original_name' => $legacyEvidence,
            'created_by' => auth()->id(),
        ]);
    }

    private function syncDriverAttachments(Request $request, int $rowIndex, int $reimbursementId, int $newDetailId, int $oldDetailId = 0, string $legacyEvidence = ''): array
    {
        if (!$this->attachmentTableReady()) {
            $uploaded = $this->getDriverRowUploadedFiles($request, $rowIndex);
            if (!empty($uploaded)) {
                $first = $this->storeAttachmentFile($uploaded[0]);
                return $first === '' ? [] : [$first];
            }
            $legacyEvidence = trim((string) $legacyEvidence);
            return $legacyEvidence === '' ? [] : [$legacyEvidence];
        }

        $kept = [];

        if ($oldDetailId > 0) {
            $this->ensureDriverLegacyAttachment($reimbursementId, $oldDetailId, $legacyEvidence);

            $oldRows = ReimbursementAttachment::where('detail_type', 'reimbursement_driver')
                ->where('detail_id', $oldDetailId)
                ->orderBy('id')
                ->get();

            // keep_attachment_ids[i][] hanya ada untuk file yang dipertahankan, jadi
            // menghapus SEMUA evidence lama membuat field itu hilang total dan
            // $keepIds jatuh ke null -- artinya "pertahankan semuanya", sehingga
            // evidence yang sudah dihapus tersalin ulang dan muncul lagi setelah
            // draft. keep_attachment_ids_present[i] tetap terkirim selama baris
            // tersebut punya lampiran tersimpan, sehingga daftar kosong bisa
            // dibedakan dari "form tidak mengirim apa pun".
            $hasKeepField = $request->has('keep_attachment_ids_present.' . $rowIndex)
                || $request->has('keep_attachment_ids.' . $rowIndex);
            $keepIds = $hasKeepField
                ? collect((array) data_get($request->input('keep_attachment_ids', []), $rowIndex, []))
                    ->map(function ($v) { return (int) $v; })
                    ->filter(function ($v) { return $v > 0; })
                    ->values()
                : null;

            foreach ($oldRows as $old) {
                if ($keepIds !== null && !$keepIds->contains((int) $old->id)) {
                    continue;
                }

                ReimbursementAttachment::create([
                    'reimbursement_id' => $reimbursementId,
                    'module' => 'driver',
                    'detail_type' => 'reimbursement_driver',
                    'detail_id' => $newDetailId,
                    'file_name' => $old->file_name,
                    'original_name' => $old->original_name,
                    'mime_type' => $old->mime_type,
                    'file_size' => (int) $old->file_size,
                    'created_by' => auth()->id(),
                ]);
                $kept[] = (string) $old->file_name;
            }
        }

        $newNames = [];
        foreach ($this->getDriverRowUploadedFiles($request, $rowIndex) as $file) {
            $originalName = '';
            $mimeType = null;
            $fileSize = 0;
            try {
                $originalName = (string) $file->getClientOriginalName();
            } catch (\Throwable $e) {
                $originalName = '';
            }
            try {
                $mimeType = $file->getClientMimeType();
            } catch (\Throwable $e) {
                $mimeType = null;
            }
            try {
                $sizeCandidate = $file->getSize();
                $fileSize = is_numeric($sizeCandidate) ? (int) $sizeCandidate : 0;
            } catch (\Throwable $e) {
                $fileSize = 0;
            }

            $stored = $this->storeAttachmentFile($file);
            if ($stored === '') {
                continue;
            }
            ReimbursementAttachment::create([
                'reimbursement_id' => $reimbursementId,
                'module' => 'driver',
                'detail_type' => 'reimbursement_driver',
                'detail_id' => $newDetailId,
                'file_name' => $stored,
                'original_name' => ($originalName !== '' ? $originalName : $stored),
                'mime_type' => $mimeType,
                'file_size' => $fileSize,
                'created_by' => auth()->id(),
            ]);
            $newNames[] = $stored;
        }

        return array_values(array_filter(array_merge($kept, $newNames)));
    }
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $id_user = auth()->user()->id;

        if (request()->ajax()) {
            if (in_array(auth()->user()->jabatan, ['superadmin', 'admin'], true)) {
                $data = Reimbursement::leftJoin('master_project', 'reimbursement.id_project', 'master_project.id')
                    ->select('reimbursement.*', 'master_project.nama', 'master_project.no_project', 'master_project.keterangan')
                    ->where('reimbursement.reimbursement_type', 1);
            } else {
                $status = $request->status;
                if ($status == null) {
                    $data = Reimbursement::leftJoin('master_project', 'reimbursement.id_project', 'master_project.id')
                        ->leftJoin('users', 'users.id', 'reimbursement.id_user')
                        ->select('reimbursement.*', 'master_project.nama', 'master_project.no_project', 'master_project.keterangan')
                        ->where('reimbursement.reimbursement_type', 1)
                        ->where('reimbursement.id_user', $id_user);
                } else {
                    $data = Reimbursement::leftJoin('master_project', 'reimbursement.id_project', 'master_project.id')
                        ->leftJoin('users', 'users.id', 'reimbursement.id_user')
                        ->select('reimbursement.*', 'master_project.nama', 'master_project.no_project', 'master_project.keterangan')
                        ->where('reimbursement.reimbursement_type', 1)
                        ->where('reimbursement.status', $request->status)
                        ->where('reimbursement.id_user', $id_user);
                }
            }

            if (isset($request->first) && $request->first != "") {
                $data = $data->whereDate('reimbursement.date', '>=', $request->first);
            }

            if (isset($request->last) && $request->last != "") {
                $data = $data->whereDate('reimbursement.date', '<=', $request->last);
            }

            if (isset($request->status) && $request->status != "" && $request->status != "ALL") {
                $data = $data->where('reimbursement.status', $request->status);
            }

            if (isset($request->driver) && $request->driver != "") {
                $data = $data->where('reimbursement.id_user', '=', $request->driver);
            }

            if (isset($request->payment_type) && $request->payment_type != "" && $request->payment_type != "ALL") {
                $paymentType = $request->payment_type;
                $data = $data->whereExists(function ($query) use ($paymentType) {
                    $query->select(DB::raw(1))
                        ->from('reimbursement_driver')
                        ->whereColumn('reimbursement_driver.reimbursement_id', 'reimbursement.id')
                        ->where('reimbursement_driver.payment_type', $paymentType);
                });
            }

            $data = $this->applyInquiryNoFilter($data, $request);

            if (auth()->user()->jabatan == 'karyawan') {
                $data = $data->where('reimbursement.id_user', auth()->user()->id);
            }

            $data = $data->orderBy('reimbursement.id', 'DESC');
            return datatables()
                ->of($data)
                ->addColumn('status_label', function ($data) {
                    if ($data->status == 0) {
                        $button = '<button" class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                    } elseif ($data->status == 1) {
                        $button = '<button  class="view btn btn-success btn-sm">APPROVED HEAD DEPT</button>';
                    } elseif ($data->status == 2) {
                        $button = '<button   class="view btn btn-success btn-sm">APPROVED HR GA</button>';
                    } elseif ($data->status == 11) {
                        $button = '<button   class="view btn btn-success btn-sm">APPROVED FINANCE SUPERVISOR</button>';
                    } elseif ($data->status == 3) {
                        $button = '<button  class=" view btn btn-success btn-sm">APPROVED FINANCE MANAGER / PROCESS SETTLEMENT</button>';
                    } elseif ($data->status == 4) {
                        $button = '<button  class="view btn btn-danger btn-sm">REJECTED</button>';
                    } elseif ($data->status == 5) {
                        $button = '<button  class="view btn btn-success btn-sm">SETTLED</button>';
                    } elseif ($data->status == 9) {
                        if ($data->mengetahui_op == '-') {
                            $meng = 'HEAD DEPT';
                        } elseif ($data->mengetahui_finance == '-') {
                            $meng = 'HR GA';
                        } elseif ($data->mengetahui_owner == '-') {
                            $meng = 'FINANCE';
                        } else {
                            $meng = '';
                        }
                        $button = '<button  class="view btn btn-danger btn-sm">REJECTED ' . $meng . '</button>';
                    } elseif ($data->status == 10) {
                        $button = '<button  class="view btn btn-warning btn-sm">DRAFT</button>';
                    }

                    return $button;
                })
                ->addColumn('action', function ($data) {
                    $buttons = '<div style="display:flex; gap:4px; align-items:center;">';

                    // Show button (always visible)
                    $buttons .= '<a href="' . route('reimbursement-driver.show', $data->id) . '" class="btn btn-info btn-sm" title="Detail" aria-label="Detail"><i class="fa fa-eye"></i></a>';

                    // Edit button (only when the user may still edit it, e.g. not while Pending)
                    if ($this->driverInquiryEditAuthorized($data)) {
                        $buttons .= '<a href="' . route('reimbursement-driver.edit', $data->id) . '" class="btn btn-primary btn-sm" title="Edit" aria-label="Edit"><i class="fa fa-edit"></i></a>';
                    }

                    // Delete button (only for status 0 or 10)
                    if (in_array((int) $data->status, [0, 10], true)) {
                        $buttons .= '<form method="POST" action="' . route('reimbursement-driver.destroy', $data->id) . '" style="display:inline-block; margin:0;" onsubmit="return confirm(\'Yakin ingin menghapus pengajuan ini?\')">'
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
                    $button = '';
                    $button .= number_format($data->nominal_pengajuan, 0, ',', '.');
                    return $button;
                })
                ->addColumn('payment_type', function ($data) {
                    $types = DB::table('reimbursement_driver')
                        ->where('reimbursement_id', $data->id)
                        ->whereNotNull('payment_type')
                        ->distinct()
                        ->pluck('payment_type')
                        ->toArray();
                    return count($types) ? implode(', ', $types) : '-';
                })
                ->editColumn('no_reimbursement', function ($data) {
                    return $data->no_reimbursement;
                })
                ->rawColumns(['status_label', 'action', 'checkbox', 'nominal_pengajuan'])
                ->make(true);
        }

        $check_approval = DB::select("SELECT count(id) AS id FROM users WHERE id_approval = '$id_user'")['0']->id;

        return view('reimbursement-driver.index', [
            'check_approval' => $check_approval,
            'project' => Master_project::get(),
            'kelompok' => Master_kelompok_kegiatan::get(),
            'daftar' => Master_daftar_rencana::get(),
            'driver' => User::whereIn(
                'id',
                Reimbursement::select('id_user')
                    ->get()
                    ->pluck('id_user')
            )->get(),
            'driverOcrEnabled' => \App\AppSetting::isDriverOcrCheckEnabled(),
        ]);
    }

    public function approval(Request $request)
    {
        if (request()->ajax()) {
            $id_user = auth()->user()->id;

            if (in_array(auth()->user()->jabatan, ['Finance', 'HR GA', 'Finance Supervisor', 'Finance Manager', 'Owner', 'superadmin', 'admin'], true)) {
                $data = Reimbursement::leftJoin('master_project', 'reimbursement.id_project', 'master_project.id')
                    ->select('reimbursement.*', 'master_project.nama', 'master_project.no_project', 'master_project.keterangan')
                    ->where('reimbursement.reimbursement_type', 1)->where('reimbursement.status', '!=',10);
            } else {
                $status = $request->status;
                if ($status == null) {
                    $data = Reimbursement::leftJoin('master_project', 'reimbursement.id_project', 'master_project.id')
                        ->leftJoin('users', 'users.id', 'reimbursement.id_user')
                        ->select('reimbursement.*', 'master_project.nama', 'master_project.no_project', 'master_project.keterangan')
                        ->where('reimbursement.reimbursement_type', 1)
                        ->where('users.id_approval', $id_user)->where('reimbursement.status', '!=',10);
                } else {
                    $data = Reimbursement::leftJoin('master_project', 'reimbursement.id_project', 'master_project.id')
                        ->leftJoin('users', 'users.id', 'reimbursement.id_user')
                        ->select('reimbursement.*', 'master_project.nama', 'master_project.no_project', 'master_project.keterangan')
                        ->where('reimbursement.reimbursement_type', 1)
                        ->where('reimbursement.status', $request->status)
                        ->where('users.id_approval', $id_user)->where('reimbursement.status', '!=',10);
                }
            }

            if (isset($request->first) && $request->first != "") {
                $data = $data->whereDate('reimbursement.date', '>=', $request->first);
            }

            if (isset($request->last) && $request->last != "") {
                $data = $data->whereDate('reimbursement.date', '<=', $request->last);
            }

            if (isset($request->status) && $request->status != "" && $request->status != "ALL") {
                $data = $data->where('reimbursement.status', $request->status);
            }

            if (isset($request->driver) && $request->driver != "") {
                $data = $data->where('reimbursement.id_user', '=', $request->driver);
            }

            if (isset($request->payment_type) && $request->payment_type != "" && $request->payment_type != "ALL") {
                $paymentType = $request->payment_type;
                $data = $data->whereExists(function ($query) use ($paymentType) {
                    $query->select(DB::raw(1))
                        ->from('reimbursement_driver')
                        ->whereColumn('reimbursement_driver.reimbursement_id', 'reimbursement.id')
                        ->where('reimbursement_driver.payment_type', $paymentType);
                });
            }

            $data = $this->applyInquiryNoFilter($data, $request);

            if (auth()->user()->jabatan == 'karyawan') {
                $data = $data->where('reimbursement.id_user', auth()->user()->id);
            }

            $data = $data->orderBy('reimbursement.id', 'DESC');
            return datatables()
                ->of($data)
                ->addColumn('action', function ($data) {
                    $button = '';
                    if ($data->status == 0) {
                        $button = '<button" class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                    } elseif ($data->status == 1) {
                        $button = '<button  class="view btn btn-success btn-sm">APPROVED HEAD DEPT</button>';
                    } elseif ($data->status == 2) {
                        $button = '<button   class="view btn btn-success btn-sm">APPROVED HR GA</button>';
                    } elseif ($data->status == 11) {
                        $button = '<button   class="view btn btn-success btn-sm">APPROVED FINANCE SUPERVISOR</button>';
                    } elseif ($data->status == 3) {
                        $button = '<button  class=" view btn btn-success btn-sm">APPROVED FINANCE MANAGER / PROCESS SETTLEMENT</button>';
                    } elseif ($data->status == 4) {
                        $button = '<button  class="view btn btn-danger btn-sm">REJECTED</button>';
                    } elseif ($data->status == 5) {
                        $button = '<button  class="view btn btn-success btn-sm">SETTLED</button>';
                    } elseif ($data->status == 9) {
                        if ($data->mengetahui_op == '-') {
                            $meng = 'HEAD DEPT';
                        } elseif ($data->mengetahui_finance == '-') {
                            $meng = 'HR GA';
                        } elseif ($data->mengetahui_owner == '-') {
                            $meng = 'FINANCE';
                        } else {
                            $meng = '';
                        }
                        $button = '<button  class="view btn btn-danger btn-sm">REJECTED ' . $meng . '</button>';
                    } elseif ($data->status == 10) {
                        $button = '<button  class="view btn btn-warning btn-sm">DRAFT</button>';
                    } elseif ($data->status == 11) {
                        $button = '<button  class="view btn btn-success btn-sm">APPROVED FINANCE SUPERVISOR</button>';
                    }
                    $button .= '&nbsp;&nbsp;';

                    return $button;
                })
                ->addColumn('checkbox', function ($data) {
                    
                    $cek = '<div class="form-check"><input class="form-check-input check-print" type="checkbox" value="'.$data->id.'"></div>';
                    return $cek;
                })
                ->editColumn('no_project', function ($data) {
                    //return $data->user->name;
                  	return $data->created_by;
                })
                ->addColumn('nominal_pengajuan', function ($data) {
                    $button = '';
                    $button .= number_format($data->nominal_pengajuan, 0, ',', '.');
                    return $button;
                })
                ->addColumn('payment_type', function ($data) {
                    $types = DB::table('reimbursement_driver')
                        ->where('reimbursement_id', $data->id)
                        ->whereNotNull('payment_type')
                        ->distinct()
                        ->pluck('payment_type')
                        ->toArray();
                    return count($types) ? implode(', ', $types) : '-';
                })
                ->editColumn('no_reimbursement', function ($data) {
                    return "<a href='" . route('reimbursement-driver.show', $data->id) . "'>" . $data->no_reimbursement . "</a>";
                })
                ->rawColumns(['action', 'checkbox', 'nominal_pengajuan', 'no_reimbursement'])
                ->make(true);
        }

        return view('reimbursement-driver.approval', [
            'project' => Master_project::get(),
            'kelompok' => Master_kelompok_kegiatan::get(),
            'daftar' => Master_daftar_rencana::get(),
            'driver' => User::whereIn(
                'id',
                Reimbursement::select('id_user')
                    ->get()
                    ->pluck('id_user')
            )->get(),
            'default_approval_status' => in_array(auth()->user()->jabatan, ['Finance', 'HR GA'], true) ? '1' : null,
        ]);
    }

    public function destroy($id)
    {
        $data = Reimbursement::where('id', $id)
            ->where('reimbursement_type', 1)
            ->first();

        if (!$data) {
            return redirect()->back()->withErrors(['Data reimbursement driver tidak ditemukan']);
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
                'reimbursement-driver',
                'delete',
                'Reimbursement driver dihapus',
                $data->no_reimbursement,
                'reimbursement',
                $data->id,
                ['status' => $data->status]
            );
            ReimbursementDriver::where('reimbursement_id', $id)->delete();
            $data->delete();
            DB::commit();

            return redirect('reimbursement-driver')->with(['success' => 'Pengajuan berhasil dihapus']);
        } catch (\Throwable $e) {
            DB::rollBack();
            return redirect()->back()->withErrors(['Gagal menghapus pengajuan: ' . $e->getMessage()]);
        }
    }

    public function getReimbursement($id)
    {
        ClaimAccess::findViewableOrAbort($id, 1);

        $data = DB::select("SELECT * FROM reimbursement WHERE id=?", [$id]);
        $detail = DB::select("SELECT * FROM reimbursement_driver WHERE reimbursement_id=?", [$id]);
        $department = DB::select("SELECT * FROM departemen");

        return view('reimbursement-driver.popup', compact('data', 'detail', 'department'));
    }

    /**
     * Nominal tiap baris (toll, parking, gasoline, others, subtotal). Subtotal
     * dihitung di sini: angka total dari browser bisa basi (mis. setelah baris
     * dihapus) atau diubah, jadi tidak pernah dipakai.
     *
     * @return array<int, array<string, int>>
     */
    private function driverRowAmounts(Request $request): array
    {
        $rows = [];
        foreach (array_keys((array) $request->input('toll', [])) as $i) {
            foreach (['toll', 'parking', 'gasoline', 'others'] as $field) {
                $rows[$i][$field] = (int) str_replace('.', '', (string) $request->input($field . '.' . $i));
            }
            $rows[$i]['subtotal'] = array_sum($rows[$i]);
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['toll' => ['Detail reimbursement wajib diisi minimal satu baris.']]);
        }

        return $rows;
    }

    /** Ganti semua baris detail klaim dengan isi form (baris & lampiran lama ikut lewat id_detail). */
    private function saveDriverRows(Request $request, Reimbursement $data, array $rowAmounts): void
    {
        ReimbursementDriver::where('reimbursement_id', $data->id)->update(['status' => 0]);

        foreach ($rowAmounts as $i => $amounts) {
            // id_detail datang dari browser: hanya baris milik klaim ini yang diakui.
            $old = ReimbursementDriver::where('reimbursement_id', $data->id)
                ->where('id', (int) $request->input('id_detail.' . $i))
                ->first();
            $oldDetailId = $old ? (int) $old->id : 0;

            $new = new ReimbursementDriver();
            $new->reimbursement_id = $data->id;
            $new->fill($amounts);
            $new->payment_type = str_replace(".", "", $request->payment_type[$i] ?? '');
            $new->remark = $request->remark[$i] ?? null;
            $new->no_invoice = $this->resolveDriverRowInvoiceNumber($request, $i, $oldDetailId ?: null, $request->no_invoice[$i] ?? null, $amounts['subtotal']);
            $new->evidence = '';
            $new->status = 1;
            $new->save();

            $allAttachmentNames = $this->syncDriverAttachments(
                $request,
                $i,
                (int) $data->id,
                (int) $new->id,
                $oldDetailId,
                $old ? (string) $old->evidence : ''
            );
            $new->evidence = $allAttachmentNames[0] ?? '';
            $new->save();
        }

        ReimbursementDriver::where('reimbursement_id', $data->id)->where('status', 0)->delete();
    }

    public function store(Request $request)
    {
        // Same date is allowed twice for Driver -- e.g. a Cash settlement and a
        // separate BDC settlement on the same day -- as long as the payment
        // type(s) don't overlap with what's already submitted for that date.
        $dateError = ReimbursementDuplicateGuard::rejectionMessageForDatePaymentTypes(
            auth()->id(),
            (string) $request->date,
            (array) ($request->payment_type ?? [])
        );
        if ($dateError) {
            return redirect()->back()->withInput()->withErrors([$dateError]);
        }

        if ($request->has('save') && !$request->has('save_draft')) {
            $status = 0;
            $notif = 'Reimbursement Successfully Submitted';
        } elseif ($request->has('save_draft')) {
            $status = 10; // DRAFT
            $notif = 'Reimbursement Successfully Saved as Draft';
        } else {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors(['Tindakan tidak dikenali. Gunakan tombol Submit atau Draft.']);
        }

        DB::beginTransaction();
        try {
            EvidenceUploadGuard::assertComplete($request);
            $rowAmounts = $this->driverRowAmounts($request);

            $data = [
                "id_user" => auth()->user()->id,
                "no_reimbursement" => "PENDING",
                "date" => $request->date,
                "reimbursement_department_id" => $request->reimbursement_department_id,
                "mengetahui_op" => "-",
                "mengetahui_finance" => "-",
                "mengetahui_owner" => "-",
                "nominal_pengajuan" => array_sum(array_column($rowAmounts, 'subtotal')),
                "status" => $status,
                "reimbursement_type" => 1,
                "created_by" => auth()->user()->name,
                "remark" => $request->remark_parent,
            ];

            $data = Reimbursement::create($data);
            $data->syncTicketNumber();
            ActivityLogger::log(
                'reimbursement-driver',
                $status == 10 ? 'draft' : 'create',
                $status == 10 ? 'Reimbursement driver disimpan sebagai draft' : 'Reimbursement driver dibuat',
                $data->no_reimbursement,
                'reimbursement',
                $data->id,
                ['status' => $status]
            );
            $this->saveDriverRows($request, $data, $rowAmounts);

            $user = User::find($data->id_user);

            DB::commit();

            if ($status != 10 && $user) {
                $this->notifyDriverSubmission($data, $user);
                $this->queueDriverApprovalReminder($data);
            }

            return redirect('reimbursement-driver')
                ->with(['success' => $notif]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return redirect()->back()->withErrors($e->validator)->withInput();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Driver reimbursement store failed', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'user_id' => auth()->id(),
            ]);

            return redirect()
                ->back()
                ->withInput()
                ->withErrors(['Error ' . $e->getMessage()]);
        }
    }

    /**
     * Same rules as tombol "Edit" / modal inquiry di resources/views/reimbursement-driver/detail.blade.php
     */
    private function driverInquiryEditAuthorized(Reimbursement $data): bool
    {
        if ((int) $data->reimbursement_type !== 1) {
            return false;
        }

        $user = auth()->user();
        $jabatan = (string) $user->jabatan;
        $status = (int) $data->status;
        $isSubmitter = (int) $user->id === (int) $data->id_user;

        // Pengaju yang juga punya peran verifikator tidak boleh buka inquiry/approve sendiri di pipeline.
        $approverJabatans = ['Direktur Operasional', 'Finance', 'HR GA', 'Finance Supervisor', 'Finance Manager', 'Owner', 'superadmin', 'admin'];
        if ($isSubmitter
            && in_array($jabatan, $approverJabatans, true)
            && in_array($status, [0, 1, 2, 11], true)) {
            return false;
        }

        // Same rules as resources/views/reimbursement-driver/detail.blade.php + index "Edit" deep-link (open inquiry modal).
        if (in_array($jabatan, ['superadmin', 'admin'], true) && in_array($status, [0, 1, 2, 9, 10, 11], true)) {
            return true;
        }
        // Align with entertainment: Head Department can open inquiry at status 0 when assigned as approver.
        if ($jabatan === 'Direktur Operasional' && $status === 0) {
            return $user->isHeadDeptApproverForSubmitter((int) $data->id_user);
        }
        if ($isSubmitter && in_array($status, [9, 10], true)) {
            return true;
        }
        if (in_array($jabatan, ['Finance', 'HR GA'], true) && $status === 1) {
            return true;
        }
        if ($jabatan === 'Finance Supervisor' && $status === 2) {
            return true;
        }
        if (in_array($jabatan, ['Owner'], true) && $status === 2) {
            return true;
        }
        if (in_array($jabatan, ['Finance Manager', 'Owner'], true) && $status === 11) {
            return true;
        }

        // Pengaju hanya boleh edit saat Draft/Rejected; Pending dst. cukup lihat detail.
        return false;
    }

    private function renderDriverDetail(string $id, bool $openEditModal): \Illuminate\Contracts\View\View
    {
        $data = $this->findDriverReimbursement($id);
        if (!$data) {
            abort(404, 'Data reimbursement driver tidak ditemukan.');
        }
        abort_unless(ClaimAccess::canView(auth()->user(), $data), 403);

        $meng = '';
        $reim = [(object) $data->getAttributes()];
        $name = optional(User::find($data->id_user))->name
            ?? (string) ($data->created_by ?: '-');
        $detail = DB::table('reimbursement_driver')
            ->where('reimbursement_id', $data->id)
            ->get()
            ->all();
        if ($detail === []) {
            $detail = [$this->emptyDriverDetailRow()];
        }

        $metode_cash = $this->resolveListkasbankName($data->metode_cash ?? null);

        return view('reimbursement-driver.detail', [
            'data' => $data,
            'meng' => $meng,
            'reim' => $reim,
            'detail' => $detail,
            'name' => $name,
            'metode_cash' => $metode_cash,
            'open_edit_modal' => $openEditModal,
            'driverOcrEnabled' => \App\AppSetting::isDriverOcrCheckEnabled(),
        ]);
    }

    public function show($id)
    {
        return $this->renderDriverDetail((string) $id, false);
    }

    public function edit($id)
    {
        $data = $this->findDriverReimbursement((string) $id);
        $open = $data && $this->driverInquiryEditAuthorized($data);

        return $this->renderDriverDetail((string) $id, (bool) $open);
    }

    public function update(Request $request, $id)
    {
        return $this->updateApproval($request, $id);
    }

    public function updateApproval(Request $request, $id)
    {
        $data = $this->findDriverReimbursement((string) $id);
        if (!$data || !$this->driverInquiryEditAuthorized($data)) {
            return redirect()->route('reimbursement-driver.show', $id)
                ->withErrors(['Pengajuan ini tidak dapat diedit pada status saat ini.']);
        }

        // id_user/created_by stay as the original submitter; an approver
        // editing the claim must not take ownership of it.
        $isOwner = (int) auth()->id() === (int) $data->id_user;
        $isSubmit = $request->has('save') && !$request->has('save_draft');
        if ($isOwner && !$isSubmit && !$request->has('save_draft')) {
            return redirect()
                ->back()
                ->withErrors(['Tindakan tidak dikenali. Gunakan tombol Submit atau Draft.']);
        }

        DB::beginTransaction();
        try {
            if (ApprovalStep::isStale($request, $data)) {
                throw ValidationException::withMessages(['status' => [ApprovalStep::STALE_MESSAGE]]);
            }
            ApprovalStep::lockUnchanged($data);
            EvidenceUploadGuard::assertComplete($request);
            $rowAmounts = $this->driverRowAmounts($request);

            $payload = [
                "date" => $request->date,
                "reimbursement_department_id" => $request->reimbursement_department_id,
                "nominal_pengajuan" => array_sum(array_column($rowAmounts, 'subtotal')),
                "remark" => $request->remark_parent,
            ];

            if ($isOwner) {
                // Draft/ditolak tidak memesan tanggalnya, jadi bisa sudah dipakai klaim lain.
                $dateError = $isSubmit ? ReimbursementDuplicateGuard::rejectionMessageForDatePaymentTypes(
                    (int) $data->id_user,
                    (string) $request->date,
                    (array) ($request->payment_type ?? []),
                    (int) $data->id
                ) : null;
                if ($dateError) {
                    throw ValidationException::withMessages(['date' => [$dateError]]);
                }

                // Pengajuan ulang mulai dari awal: tanda tangan putaran lama tidak berlaku lagi.
                $payload += ['status' => $isSubmit ? 0 : 10] + ApprovalRollback::columnsToReset(0);
                if ($isSubmit) {
                    $payload += ['reject_reason' => null, 'reject_by' => null];
                }
            }

            $data->update($payload);

            $isDraft = $isOwner && !$isSubmit;
            $description = 'Reimbursement driver diperbaharui';
            if ($isDraft) {
                $description .= ' sebagai draft';
            } elseif (!$isOwner) {
                $description .= ' oleh approver';
            }
            ActivityLogger::log(
                'reimbursement-driver',
                $isDraft ? 'draft' : 'update',
                $description,
                $data->no_reimbursement,
                'reimbursement',
                $data->id,
                ['status' => $data->status]
            );

            $this->saveDriverRows($request, $data, $rowAmounts);

            DB::commit();
        } catch (ValidationException $e) {
            DB::rollBack();
            return redirect()->back()->withErrors($e->validator)->withInput();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Driver reimbursement update failed', [
                'reimbursement_id' => $data->id,
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
                'user_id' => auth()->id(),
            ]);

            return redirect()
                ->back()
                ->withErrors(['Error ' . $e->getMessage()]);
        }

        if (!$isOwner) {
            // Tombol Submit inquiry untuk verifikator: simpan perubahan lalu proses
            // approval tahap yang sama dengan tombol "Approve" (WA + status).
            if ($isSubmit) {
                return app(ReimbursementController::class)->approve($request, $data->id);
            }

            return redirect()
                ->back()
                ->with(['success' => 'Reimbursement Successfully Updated']);
        }

        $user = $isSubmit ? User::find($data->id_user) : null;
        if ($user) {
            $this->notifyDriverSubmission($data->fresh(), $user, true);
            $this->queueDriverApprovalReminder($data->fresh());
        }

        return redirect()
            ->back()
            ->with(['success' => $isSubmit ? 'Reimbursement Successfully Submitted' : 'Reimbursement Successfully Saved as Draft']);
    }

    function approve(Request $requset, $id)
    {
        $data = Reimbursement::find($id);
        if (!$data) {
            return redirect()
                ->back()
                ->withErrors(['Reimbursement tidak ditemukan']);
        }

        $user = auth()->user();
        $isSuperadmin = in_array($user->jabatan, ['superadmin', 'admin'], true);

        if ((int) auth()->id() === (int) $data->id_user && !$isSuperadmin) {
            return redirect()
                ->back()
                ->withErrors(['Anda tidak dapat menyetujui pengajuan reimbursement yang Anda buat sendiri.']);
        }

        if ($data->status == 0 && ($user->jabatan == "Direktur Operasional" || $isSuperadmin)) {
            if ($user->jabatan == "Direktur Operasional" && !$user->isHeadDeptApproverForSubmitter((int) $data->id_user)) {
                return redirect()
                    ->back()
                    ->withErrors(['Anda bukan Head Department yang ditunjuk untuk pengajuan ini.']);
            }
            $data->update([
                'status' => 1,
                'mengetahui_op' => $user->name,
            ]);
        } elseif ($data->status == 1 && in_array($user->jabatan, ['Finance', 'HR GA', 'superadmin', 'admin'], true)) {
            $data->update([
                'status' => 2,
                'mengetahui_finance' => $user->name,
            ]);
        } elseif ($data->status == 2 && $user->jabatan == "Finance Supervisor") {
            $data->update([
                'status' => 11,
                'menyetujui_finance_supervisor' => $user->name,
            ]);
            $this->notifyDriverFinanceSupervisorApproved($data->fresh());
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
            'reimbursement-driver',
            'approve',
            'Reimbursement driver disetujui',
            $data->no_reimbursement,
            'reimbursement',
            $data->id,
            ['status' => $data->status]
        );
        return redirect()
            ->back()
            ->with(['success' => "Berhasil disetujui"]);
    }

    public function approveMultiple($id)
    {
        $idsArray = array_map('intval', explode(',', $id));
      	$user = auth()->user();
        $jab = $user->jabatan;
        $isSuperadmin = in_array($jab, ['superadmin', 'admin'], true);

        $rows = Reimbursement::whereIn('id', $idsArray)->where('reimbursement_type', 1)->get();
        $idsArray = $rows->pluck('id')->all();
        if ($rows->isEmpty()) {
            return response()->json(['message' => 'Tidak ada data'], 422);
        }
        if ($rows->pluck('status')->unique()->count() !== 1) {
            return response()->json(['message' => 'Pilih klaim dengan status yang sama.'], 422);
        }
        $bulkStatus = (int) $rows->first()->status;
        $status = $bulkStatus;

        $canBulk = ($bulkStatus === 0 && ($jab === 'Direktur Operasional' || $isSuperadmin))
            || ($bulkStatus === 1 && ($jab === 'Finance' || $jab === 'HR GA' || $isSuperadmin))
            || ($bulkStatus === 2 && ($jab === 'Owner' || $jab === 'Finance Supervisor' || $isSuperadmin))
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
        } else if ($bulkStatus === 1 && ($jab === 'Finance' || $jab === 'HR GA' || $isSuperadmin)) {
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
            'reimbursement-driver',
            'approve_multiple',
            'Reimbursement driver disetujui secara massal',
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
                    FonnteMessenger::send($user->phoneNumber,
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
                        url('/reimbursement-driver/' . $row->id)
                    );

                    $hr_ga = DB::select("SELECT * FROM users WHERE jabatan='Finance'");

                    foreach($hr_ga as $hr) {

                        FonnteMessenger::send($hr->phoneNumber,
                            "Hai *" .
                            $hr->name .
                            "*,\n\nPengajuan reimbursement nama *".$row->created_by."*  dengan nomor *" .
                            $row->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($row->nominal_pengajuan, 0, ',', '.') .
                            "* telah diterima oleh Head Department.\n\nSaat ini sedang menunggu Proses Verifikasi Anda.\n\nTerima kasih.
                                     \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-driver/' . $row->id)
                        );
                    }
                }

                if ($bulkStatus === 1 && ($jab === 'Finance' || $jab === 'HR GA' || $isSuperadmin)) {
                    $this->notifyDriverHrGaApproved($row, auth()->user()->name);
                }

                if ($bulkStatus === 2 && $jab === 'Finance Supervisor') {
                    $this->notifyDriverFinanceSupervisorApproved($row);
                }

                if (($bulkStatus === 2 && ($jab === 'Owner' || $isSuperadmin)) || ($bulkStatus === 11 && ($jab === 'Finance Manager' || $jab === 'Owner' || $isSuperadmin)) || ($bulkStatus === 3 && ($jab === 'Owner' || $isSuperadmin))) {
                    FonnteMessenger::send($user->phoneNumber,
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
                        url('/reimbursement-driver/' . $row->id)
                    );

                    $finance = DB::select("SELECT * FROM users WHERE jabatan='Owner'");

                    foreach($finance as $fn) {

                        FonnteMessenger::send($fn->phoneNumber,
                            "Hai *" .
                            $fn->name .
                            "*,\n\nPengajuan reimbursement nama *".$row->created_by."*  dengan nomor *" .
                            $row->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($row->nominal_pengajuan, 0, ',', '.') .
                            "* telah disetujui oleh Finance.\n\nSilahkan lakukan proses Pencairan.\n\nTerima kasih.
                                     \n\nKlik untuk melihat detail pengajuan : " .
                            url('/reimbursement-driver/' . $row->id)
                        );

                    }
                } 
            }
        }

        return response()->json(['message' => 'Status updated & WA sent']);

    }

    function print(Request $request)
    {
        $startDate = ($request->start === null || $request->start === '' || $request->start === 'null')
            ? '-'
            : $request->start;
        $endDate = ($request->end === null || $request->end === '' || $request->end === 'null')
            ? '-'
            : $request->end;

        if (isset($request->selected)) {
            
            $selected = Reimbursement::whereIn('id', array_map('intval', explode(',', $request->selected)))
                ->where('reimbursement_type', 1)
                ->get()
                ->filter(function ($claim) {
                    return ClaimAccess::canView(auth()->user(), $claim);
                })
                ->pluck('id')
                ->implode(',');
            if ($selected === '') {
                return 'Data not found.';
            }
            $data  = DB::select( "SELECT * FROM reimbursement WHERE id IN ($selected)");
            $detail  = DB::select( "SELECT no_reimbursement, date, reimbursement.created_at, reimbursement.remark, SUM(toll) as toll,sum(parking) as parking,sum(gasoline) as gasoline,sum(others) as others,sum(subtotal) as subtotal, GROUP_CONCAT(DISTINCT reimbursement_driver.payment_type ORDER BY reimbursement_driver.payment_type SEPARATOR ', ') as payment_type, mengetahui_op, mengetahui_finance, mengetahui_owner, reimbursement.no_reimbursement FROM reimbursement_driver LEFT JOIN reimbursement ON reimbursement.id = reimbursement_driver.reimbursement_id WHERE reimbursement_id IN ($selected) GROUP BY reimbursement.id");
            $requestedDriverId = ($request->driver == 'null' || $request->driver == "" || $request->driver == null)
                ? null
                : (int) $request->driver;
            $fallbackDriverId = !empty($data) ? (int) ($data[0]->id_user ?? 0) : 0;
            $user = User::find($requestedDriverId ?: $fallbackDriverId);
            $total_toll = DB::select( "SELECT sum(toll) AS total FROM reimbursement_driver WHERE reimbursement_id IN ($selected)")['0']->total;
            $total_parking = DB::select( "SELECT sum(parking) AS total FROM reimbursement_driver WHERE reimbursement_id IN ($selected)")['0']->total;
            $total_gasoline = DB::select( "SELECT sum(gasoline) AS total FROM reimbursement_driver WHERE reimbursement_id IN ($selected)")['0']->total;
            $total_others = DB::select( "SELECT sum(others) AS total FROM reimbursement_driver WHERE reimbursement_id IN ($selected)")['0']->total;
            $total = DB::select( "SELECT sum(subtotal) AS total FROM reimbursement_driver WHERE reimbursement_id IN ($selected)")['0']->total;
            

            return view('print.driver-reimbursement-checkbox', [
                'data' => $data,
                'detail' => $detail,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'user' => $user,
                'total_toll' => $total_toll,
                'total_parking' => $total_parking,
                'total_gasoline' => $total_gasoline,
                'total_others' => $total_others,
                'total' => $total,
            ]);
            

        } else {

            $data = ReimbursementDriver::selectRaw("SUM(toll) as toll,sum(parking) as parking,sum(gasoline) as gasoline,sum(others) as others,sum(subtotal) as total, GROUP_CONCAT(DISTINCT reimbursement_driver.payment_type ORDER BY reimbursement_driver.payment_type SEPARATOR ', ') as payment_type, date, reimbursement.remark, name, vehicleNo, mengetahui_op, mengetahui_finance, mengetahui_owner , reimbursement.no_reimbursement, reimbursement.created_at, reimbursement.id_user")->join('reimbursement', 'reimbursement.id', '=', 'reimbursement_driver.reimbursement_id')->join('users', 'users.id', '=', 'reimbursement.id_user');
            
            $targetUserId = ($request->driver == 'null' || $request->driver == "" || $request->driver == null)
                ? auth()->user()->id
                : $request->driver;
            $targetUser = User::find($targetUserId);
            $head_dept = $targetUser && !empty($targetUser->nama_approval)
                ? $targetUser->nama_approval
                : '-';
            

            if (isset($request->start)) {
                $data = $data->whereDate('reimbursement.date', '>=', $request->start);
            }

            if (isset($request->end)) {
                $data = $data->whereDate('reimbursement.date', '<=', $request->end);
            }

            if (isset($request->status) && $request->status != "" && $request->status != "ALL") {
                $data = $data->where('reimbursement.status', $request->status);
            }

            if (isset($request->driver) && $request->driver != "" && $request->driver != "null") {
                $data = $data->where('reimbursement.id_user', '=', $request->driver);
            }

            if (isset($request->payment_type) && $request->payment_type != "" && $request->payment_type != "ALL") {
                $data = $data->where('reimbursement_driver.payment_type', $request->payment_type);
            }

            if (JabatanClassifier::isEmployeeLike(auth()->user()->jabatan)) {
                $data = $data->where('reimbursement.id_user', auth()->user()->id);
            }

            $rows = $data->groupBy('reimbursement.id', 'reimbursement.id_user')->get();
            $requestedDriverId = ($request->driver == 'null' || $request->driver == "" || $request->driver == null)
                ? null
                : (int) $request->driver;
            $fallbackDriverId = $rows->isNotEmpty() ? (int) ($rows->first()->id_user ?? 0) : 0;
            $user = User::find($requestedDriverId ?: $fallbackDriverId);

            if ($rows->count() == 0) {
                return "Data not found. Please make sure the <strong>search button has been clicked first</strong>.";
            } else {
                return view('print.driver-reimbursement', [
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'data' => $rows,
                    // 'obj' => Reimbursement::,
                    'user' => $user,
                    'head_dept' => $head_dept,
                ]);
            }
            
        }
        
    }
}
