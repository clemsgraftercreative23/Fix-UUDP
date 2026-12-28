<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\ReimbursementAttachment;
use App\Reimbursement;
use App\ReimbursementDetail;
use App\Master_project;
use App\Master_kelompok_kegiatan;
use App\Master_daftar_rencana;
use App\Repositories\ApprovalReminderRepository;
use App\Support\ActivityLogger;
use App\Support\ApprovalRollback;
use App\Support\FonnteMessenger;
use App\Support\JabatanClassifier;
use App\Support\ReimbursementWaMessage;
use DB;
use App\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
class ReimbursementController extends Controller
{
    private function resolveReimbursementModule($type)
    {
        if ((int) $type === 1) {
            return 'reimbursement-driver';
        }
        if ((int) $type === 2) {
            return 'reimbursement-travel';
        }
        if ((int) $type === 3) {
            return 'reimbursement-entertaiment';
        }
        if ((int) $type === 4) {
            return 'reimbursement-medical';
        }
        return 'reimbursement';
    }

    public function __construct()
    {
        $this->middleware('auth');
    }

    public function checkDuplicateDate(Request $request)
    {
        $type = (int) $request->input('reimbursement_type');
        $dates = \App\Support\DuplicateDateChecker::normalizeDates($request->input('dates'), $request->input('date'));

        if (!$type || empty($dates)) {
            return response()->json([
                'duplicate' => false,
                'code' => 'INVALID_REQUEST',
                'message' => 'Reimbursement type and submission date are required.',
            ], 422);
        }

        $excludeId = $request->filled('exclude_id') ? (int) $request->input('exclude_id') : null;

        // Driver: same date is allowed twice as long as the payment type(s)
        // don't overlap with what's already submitted for that date (see
        // ReimbursementDuplicateGuard::findDuplicateDatePaymentTypes()) --
        // every other type keeps the plain "date already used" check.
        $paymentTypes = (array) $request->input('payment_types', []);
        if ($type === 1 && !empty($paymentTypes)) {
            $message = \App\Support\ReimbursementDuplicateGuard::rejectionMessageForDatePaymentTypes(
                auth()->id(),
                (string) ($dates[0] ?? ''),
                $paymentTypes,
                $excludeId
            );

            return response()->json([
                'duplicate' => $message !== null,
                'message' => $message,
            ]);
        }

        // Travel: the real trip dates are one row per day in
        // reimbursement_travel, not the header's reimbursement.date (which is
        // only the first leg), so it needs its own lookup. Still scoped to this
        // one applicant -- two people travelling on the same date is normal;
        // only re-claiming a day you already claimed yourself is worth a warning.
        $existingDates = $type === 2
            ? \App\Support\ReimbursementDuplicateGuard::findDuplicateTravelTripDates(auth()->id(), $dates, $excludeId)
            : \App\Support\ReimbursementDuplicateGuard::findDuplicateDates(auth()->id(), $type, $dates, $excludeId);

        return response()->json(\App\Support\DuplicateDateChecker::buildResponse($dates, $existingDates));
    }

    public function checkDuplicateInvoice(Request $request)
    {
        $numbers = \App\Support\DuplicateInvoiceChecker::normalizeNumbers(
            $request->input('numbers'),
            $request->input('no_invoice')
        );

        if (empty($numbers)) {
            return response()->json([
                'duplicate' => false,
                'code' => 'INVALID_REQUEST',
                'message' => 'Nomor invoice/receipt wajib diisi.',
            ], 422);
        }

        $excludeId = $request->filled('exclude_id') ? (int) $request->input('exclude_id') : null;
        $usedNumbers = \App\Support\ReimbursementDuplicateGuard::findDuplicateInvoiceNumbers($numbers, $excludeId);

        return response()->json(\App\Support\DuplicateInvoiceChecker::buildBatchResponse($numbers, $usedNumbers));
    }

    /**
     * Fast-feedback mirror of TravelReimbursementController::resolveReferencedRowInvoice():
     * given a typed No. Invoice/Receipt number, look up who already claimed
     * it (a co-traveler's row) so the UI can show found/not-found before the
     * form is actually submitted. Stateless -- no DB write. The real,
     * unbypassable resolution happens server-side when the item is saved.
     */
    public function checkEvidenceReference(Request $request)
    {
        $number = \App\Support\DuplicateInvoiceChecker::normalizeNumber($request->input('no_invoice'));
        if ($number === '') {
            return response()->json(['found' => false, 'message' => 'Enter the Invoice/Receipt No. you want to reference.']);
        }

        $excludeId = $request->filled('exclude_id') ? (int) $request->input('exclude_id') : null;
        $owner = \App\Support\ReimbursementDuplicateGuard::findClaimOwnerByInvoiceNumber($number, $excludeId);

        if (!$owner) {
            return response()->json([
                'found' => false,
                'message' => "No. Invoice/Receipt \"{$number}\" was not found in any other reimbursement submission.",
            ]);
        }

        if ($owner['user_id'] === (int) auth()->id()) {
            return response()->json([
                'found' => false,
                'self' => true,
                'message' => 'This number is your own claim in another submission -- references are only for proof that belongs to a different co-traveler.',
            ]);
        }

        return response()->json([
            'found' => true,
            'owner_name' => $owner['user_name'],
            'reimbursement_id' => $owner['reimbursement_id'],
            'message' => 'Found -- the proof of ' . $owner['user_name'] . ' will be referenced for this row.',
        ]);
    }

    /**
     * Travel-only, self only: warns as soon as a Transaction Date is typed/changed
     * if it falls within 3 days of a date the SAME user already has on a DIFFERENT
     * Travel reimbursement (see ReimbursementDuplicateGuard::findOwnTravelDateWindowConflict()
     * for why "different reimbursement" matters -- a multi-day trip's own consecutive
     * days must never trip this). Advisory only: nothing here blocks store()/update(),
     * this is a fast heads-up so a mistaken/duplicate date entry gets caught before
     * the user finishes filling the whole form.
     */
    public function checkTravelDateWindow(Request $request)
    {
        $date = trim((string) $request->input('date'));
        if ($date === '') {
            return response()->json(['blocked' => false, 'message' => null]);
        }

        $excludeId = $request->filled('exclude_id') ? (int) $request->input('exclude_id') : null;
        $conflict = \App\Support\ReimbursementDuplicateGuard::findOwnTravelDateWindowConflict((int) auth()->id(), $date, $excludeId);

        if (!$conflict) {
            return response()->json(['blocked' => false, 'message' => null]);
        }

        return response()->json([
            'blocked' => true,
            'conflicting_date' => $conflict['date'],
            'reimbursement_id' => $conflict['reimbursement_id'],
            'message' => 'This date is close (within 3 days) to your other Travel submission dated '
                . \Carbon\Carbon::parse($conflict['date'])->translatedFormat('d M Y')
                . '. Make sure this is not a duplicate entry of the same trip.',
        ]);
    }

    /**
     * Early-warning AJAX check for forms with one header-level tanggal +
     * No Invoice + Nominal (currently Medical): a duplicate is only flagged
     * when ALL THREE match an existing claim (business decision, Sep 2026)
     * -- date-only or invoice-only reuse is not, on its own, a reason to
     * warn. Mirrors ReimbursementDuplicateGuard::rejectionMessageForInvoiceLine(),
     * the same check store() runs as the real, unbypassable gate.
     */
    public function checkDuplicateInvoiceLine(Request $request)
    {
        $number = \App\Support\DuplicateInvoiceChecker::normalizeNumber($request->input('no_invoice'));
        $date = trim((string) $request->input('date'));
        $amount = $request->input('amount');

        if ($number === '' || $date === '' || !is_numeric($amount)) {
            return response()->json([
                'duplicate' => false,
                'code' => 'INVALID_REQUEST',
                'message' => 'Tanggal, No Invoice, dan Nominal wajib diisi.',
            ], 422);
        }

        $excludeId = $request->filled('exclude_id') ? (int) $request->input('exclude_id') : null;
        $message = \App\Support\ReimbursementDuplicateGuard::rejectionMessageForInvoiceLine($number, $date, $amount, $excludeId);

        return response()->json([
            'duplicate' => $message !== null,
            'code' => $message !== null ? 'DUPLICATE_INVOICE_LINE' : 'OK',
            'message' => $message ?? 'This date, Invoice No., and amount have not been submitted before.',
        ]);
    }

    /**
     * Travel-only: fast-feedback endpoint for the single "Step 1: Upload
     * Evidence" upload per day (see the Sep 2026 redesign moving evidence
     * from per expense-line row to once per day). OCRs the photo for the
     * "OCR Result (Auto-filled)" summary panel (Transaction Date, Merchant/
     * Hotel Name, Amount, Currency, plus the not-shown-but-still-checked No.
     * Invoice/Receipt), and runs the same same_trip_offer/mess_relation/
     * plain-duplicate checks verifyReceiptOcr() runs per row -- now scoped to
     * the whole day instead of a single cost line. Stateless -- no DB write.
     * The real, unbypassable block happens server-side at store()/updateInquiry()
     * time (see TravelReimbursementController).
     *
     * $request->date is the Transaction Date field's current value; it may
     * still be empty when the user uploads before picking a date, in which
     * case the OCR-extracted transaction_date (if any) is used instead for
     * the duplicate/relation checks below -- the invoice's own date is the
     * one that actually matters for those, not whatever the field happens to
     * show yet.
     */
    public function verifyDayEvidenceOcr(Request $request)
    {
        if (!$request->hasFile('receipt')) {
            return response()->json([
                'status' => 'skipped',
                'extracted_no_invoice' => null,
                'extracted_amount' => null,
                'extracted_transaction_date' => null,
                'extracted_merchant_name' => null,
                'extracted_currency' => null,
                'message' => 'There is no file to verify.',
                'duplicate' => false,
                'duplicate_message' => null,
            ], 422);
        }

        $verifier = new \App\Support\ReceiptOcrVerifier();
        $result = $verifier->read($request->file('receipt'));
        $result['status'] = $result['status'] ?? 'unavailable';
        // Map the verifier's extracted_* keys onto the same top-level result array
        // verifyReceiptOcr() uses, so the frontend's existing buildBadgeMessage()/
        // renderBadge() helpers (reimbursement-ocr-check.js) keep working unmodified.
        $result['extracted_no_invoice'] = $result['extracted_no_invoice'] ?? null;
        $result['extracted_amount'] = $result['extracted_amount'] ?? null;

        $excludeReimbursementId = $request->filled('exclude_id') ? (int) $request->input('exclude_id') : null;
        $duplicateMessage = null;
        $sameTripBlocked = null;
        $sameTripOffer = null;

        $effectiveDate = trim((string) $request->input('date'));
        if ($effectiveDate === '') {
            $effectiveDate = (string) ($result['extracted_transaction_date'] ?? '');
        }

        if (!empty($result['extracted_no_invoice'])) {
            $normalized = \App\Support\DuplicateInvoiceChecker::normalizeNumber($result['extracted_no_invoice']);
            $duplicateMessage = \App\Support\ReimbursementDuplicateGuard::rejectionMessageForInvoiceNumbers([$normalized], $excludeReimbursementId);

            // NOTE: a different user's invoice NEVER auto-links here (no
            // silent Stay(MESS) trip override). It always flows into the
            // standard pipeline below so the user gets a red popup
            // (same-trip offer / blocked info / plain duplicate) and, on
            // Yes, links allowance-only with Request Information left
            // fully editable -- only Expense Details lock.
            if ($duplicateMessage !== null) {
                $owner = \App\Support\ReimbursementDuplicateGuard::findClaimOwnerByInvoiceNumber($normalized, $excludeReimbursementId);
                // Only a genuine same-trip co-traveler gets the offer: owner's expense
                // approved AND the trip dates overlap; otherwise it stays a real duplicate.
                $tripFrom = trim((string) $request->input('range_from')) ?: $effectiveDate;
                $tripTo = trim((string) $request->input('range_to')) ?: $tripFrom;
                $blockReason = ($owner && $owner['user_id'] !== (int) auth()->id())
                    ? \App\Support\ReimbursementDuplicateGuard::sameTripBlockReason($owner, $tripFrom, $tripTo)
                    : 'own_or_unknown';
                if ($owner && in_array($blockReason, ['not_approved', 'no_overlap'], true)) {
                    // Same-trip candidate that is not eligible yet: same modal look as the
                    // offer, but info-only, with the reason in the yellow note.
                    $sameTripBlocked = [
                        'no_invoice' => $normalized,
                        'owner_name' => $owner['user_name'],
                        'ticket_number' => $owner['ticket_number'],
                        'message' => "Invoice {$normalized} has already been submitted by {$owner['user_name']} for their expenses on UUDP ticket {$owner['ticket_number']}. Are you traveling together and only using that invoice to claim the travel allowance?",
                        'note' => $blockReason === 'not_approved'
                            ? 'The claim of this invoice owner has not been approved yet, so it cannot be used as a Travel Allowance reference. Please remove this attachment and use your own invoice/receipt, or try again after that claim is approved.'
                            : "Your trip dates do not overlap with the invoice owner's trip ({$owner['date_from']} to {$owner['date_to']}), so it cannot be used as a Travel Allowance reference. Check the Business Trip Date Range/the day date, or use your own invoice/receipt.",
                    ];
                }
                if ($owner && $blockReason === null) {
                    $sameTripOffer = [
                        'no_invoice' => $normalized,
                        'owner_name' => $owner['user_name'],
                        'ticket_number' => $owner['ticket_number'],
                        'message' => "Invoice {$normalized} has already been submitted by {$owner['user_name']} for their expenses on UUDP ticket {$owner['ticket_number']}. Are you traveling together and only using that invoice to claim the travel allowance?",
                    ];
                }
            }
        }

        $result['duplicate'] = $duplicateMessage !== null;
        $result['duplicate_message'] = $duplicateMessage;
        $result['same_trip_offer'] = $sameTripOffer;
        $result['same_trip_blocked'] = $sameTripBlocked;
        // Kept (always null here) so the response shape stays stable; the
        // day-level travel flow no longer auto-links Mess/Hotel invoices.
        $result['mess_relation'] = null;

        return response()->json($result);
    }

    /**
     * Fast-feedback endpoint hit right after a receipt photo is attached
     * client-side: OCRs the photo to extract its No. Invoice/Receipt (no
     * longer typed by the user -- this IS the value) and checks it for
     * duplicates. Amount is not verified against the receipt -- it's manual
     * input only. Stateless -- no DB write. The real, unbypassable block
     * happens server-side when the item is actually saved (see
     * TravelReimbursementController/EntertaimentReimbursementController
     * extractReceiptInvoiceNumber() / guardAgainstDuplicateRowInvoice()).
     */
    public function verifyReceiptOcr(Request $request)
    {
        if (!$request->hasFile('receipt')) {
            return response()->json([
                'status' => 'skipped',
                'extracted_no_invoice' => null,
                'extracted_amount' => null,
                'message' => 'There is no file to verify.',
                'duplicate' => false,
                'duplicate_message' => null,
            ], 422);
        }

        $verifier = new \App\Support\ReceiptOcrVerifier();
        $result = $verifier->read($request->file('receipt'));

        $excludeReimbursementId = $request->filled('exclude_id') ? (int) $request->input('exclude_id') : null;
        $duplicateMessage = null;
        $sameTripOffer = null;
        $messRelation = null;
        if (!empty($result['extracted_no_invoice'])) {
            $normalized = \App\Support\DuplicateInvoiceChecker::normalizeNumber($result['extracted_no_invoice']);
            $duplicateMessage = \App\Support\ReimbursementDuplicateGuard::rejectionMessageForInvoiceNumbers([$normalized], $excludeReimbursementId);

            if ($duplicateMessage !== null && $request->input('reimbursement_type') === 'travel') {
                // Shared Mess/Hotel invoice (most specific, checked first): the
                // co-traveler's row is on the EXACT SAME calendar date -- this is
                // the expected shape of one bill split between two travelers, not
                // a fraud-shaped duplicate. Auto-select Trip Type = Stay(MESS) on
                // this row instead of just offering a reference-conversion.
                $travelDate = trim((string) $request->input('travel_date'));
                if ($travelDate !== '') {
                    $messOwner = \App\Support\ReimbursementDuplicateGuard::findSameDayMessRelation(
                        $normalized,
                        $travelDate,
                        (int) auth()->id(),
                        $excludeReimbursementId
                    );
                    if ($messOwner) {
                        $messTripTypeId = \App\TravelTripType::where('name', 'Stay(MESS)')->value('id');
                        $messRelation = [
                            'no_invoice' => $normalized,
                            'owner_name' => $messOwner['user_name'],
                            'date' => $messOwner['date'],
                            'trip_type_id' => $messTripTypeId,
                            'message' => "Invoice {$normalized} dated {$messOwner['date']} is the same as the Mess/Hotel invoice of {$messOwner['user_name']} -- a shared trip was detected. Trip Type is automatically set to Stay(MESS).",
                        ];
                    }
                }

                // Same-trip legitimate duplicate (Travel only, general case): the
                // invoice is already claimed by a co-traveler on a DIFFERENT date
                // (e.g. multi-day trip), but the current user may just be after
                // Allowance on this row, not re-billing the same expense. Offer to
                // convert this row to a reference instead of hard-blocking -- the
                // frontend shows a confirm dialog and, on "Ya, Lanjutkan",
                // resubmits the row without the file so it goes through
                // resolveReferencedRowInvoice() (see TravelReimbursementController)
                // instead of this OCR path.
                if ($messRelation === null) {
                    $owner = \App\Support\ReimbursementDuplicateGuard::findClaimOwnerByInvoiceNumber($normalized, $excludeReimbursementId);
                    if ($owner && $owner['user_id'] !== (int) auth()->id()) {
                        $sameTripOffer = [
                            'no_invoice' => $normalized,
                            'owner_name' => $owner['user_name'],
                            'ticket_number' => $owner['ticket_number'],
                            'message' => "Invoice {$normalized} has already been submitted by {$owner['user_name']} for their expenses on UUDP ticket {$owner['ticket_number']}. Are you traveling together and only using that invoice to claim the travel allowance?",
                        ];
                    }
                }
            }
        }

        $result['duplicate'] = $duplicateMessage !== null && $messRelation === null;
        $result['duplicate_message'] = $messRelation === null ? $duplicateMessage : null;
        $result['same_trip_offer'] = $sameTripOffer;
        $result['mess_relation'] = $messRelation;

        return response()->json($result);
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

    private function getRowUploadedFiles(Request $request, int $index): array
    {
        $files = [];

        $legacyFile = data_get($request->file('file'), $index);
        if ($legacyFile instanceof UploadedFile) {
            $files[] = $legacyFile;
        }

        $legacyProof = data_get($request->file('proof'), $index);
        if ($legacyProof instanceof UploadedFile) {
            $files[] = $legacyProof;
        }

        $batch = data_get($request->file('attachments'), $index);
        if ($batch instanceof UploadedFile) {
            $files[] = $batch;
        } elseif (is_array($batch)) {
            foreach ($batch as $candidate) {
                if ($candidate instanceof UploadedFile) {
                    $files[] = $candidate;
                }
            }
        }

        return $files;
    }

    private function buildAttachmentPayload(int $reimbursementId, string $detailType, int $detailId, string $storedFile, ?UploadedFile $uploadedFile = null): array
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
                $originalName = $storedFile;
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
        }

        return [
            'reimbursement_id' => $reimbursementId,
            'module' => 'reimbursement',
            'detail_type' => $detailType,
            'detail_id' => $detailId,
            'file_name' => $storedFile,
            'original_name' => $originalName,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'created_by' => auth()->id(),
        ];
    }

    private function storeUploadedFiles(array $uploadedFiles): array
    {
        $stored = [];

        foreach ($uploadedFiles as $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }

            $storedName = $this->storeAttachmentFile($file);
            if ($storedName === '') {
                continue;
            }

            $stored[] = [
                'file' => $file,
                'stored' => $storedName,
            ];
        }

        return $stored;
    }
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        if (request()->ajax()) {
            $data = Reimbursement::leftJoin('master_project', 'reimbursement.id_project', 'master_project.id')->select('reimbursement.*', 'master_project.nama', 'master_project.no_project', 'master_project.keterangan');

            if (auth()->user()->jabatan == 'karyawan') {
                $data = $data->where('reimbursement.id_user', auth()->user()->id);
            }

            if (!empty($request->first) && !empty($request->last)) {
                $first = $request->first;
                $last = $request->last;
                $tahun = date("Y");
                $from = $tahun . '-' . $first . '-01';
                $to = $tahun . '-' . $last . '-30';

                $data = $data->whereBetween('reimbursement.created_at', [$from, $to]);
            }

            $data = $data->orderBy('reimbursement.id', 'DESC');
            return datatables()
                ->of($data)
                ->addColumn('action', function ($data) {
                    if ($data->status == 0) {
                        $button = '<button" class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                    } elseif ($data->status == 1) {
                        $button = '<button  class="view btn btn-success btn-sm">APPROVED Direktur Operasional</button>';
                    } elseif ($data->status == 2) {
                        $button = '<button   class="view btn btn-success btn-sm">APPROVED Financec</button>';
                    } elseif ($data->status == 3) {
                        $button = '<button  class=" view btn btn-success btn-sm">APPROVED Owner</button>';
                    } elseif ($data->status == 4) {
                        $button = '<button  class="view btn btn-danger btn-sm">TOLAK</button>';
                    } elseif ($data->status == 5) {
                        $button = '<button  class="view btn btn-success btn-sm">DICAIRKAN</button>';
                    } elseif ($data->status == 9) {
                        $button = '<button  class="view btn btn-danger btn-sm">REJECTED</button>';
                    } elseif ($data->status == 10) {
                        $button = '<button  class="view btn btn-warning btn-sm">DRAFT</button>';
                    } elseif ($data->status == 11) {
                        $button = '<button  class="view btn btn-success btn-sm">APPROVED FINANCE SUPERVISOR</button>';
                    }
                    $button .= '&nbsp;&nbsp;';

                    return $button;
                })
                ->editColumn('no_project', function ($data) {
                    if ($data->id_project == null) {
                        return $data->remark;
                    }
                    return $data->no_project;
                })
                ->addColumn('nominal_pengajuan', function ($data) {
                    $button = '';
                    $button .= number_format($data->nominal_pengajuan, 0, ',', '.');
                    return $button;
                })
                ->editColumn('no_reimbursement', function ($data) {
                    return "<a href='" . route('reimbursement.show', $data->id) . "'>" . $data->no_reimbursement . "</a>";
                })
                ->rawColumns(['action', 'nominal_pengajuan', 'no_reimbursement'])
                ->make(true);
        }

        return view('reimbursement.index', [
            'project' => Master_project::get(),
            'kelompok' => Master_kelompok_kegiatan::get(),
            'daftar' => Master_daftar_rencana::get(),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        DB::beginTransaction();

        try {
            $data = [
                "id_user" => auth()->user()->id,
                "no_reimbursement" => "UUPD-REIMBURSE-00" . (Reimbursement::count() + 1),
                "mengetahui_op" => "-",
                "mengetahui_finance" => "-",
                "mengetahui_owner" => "-",
                "nominal_pengajuan" => str_replace('.', '', $request->total_pengajuan),
                "status" => 0,
                "created_by" => auth()->user()->name,
                "id_project" => $request->id_project,
                "remark" => $request->keterangan_project,
            ];

            $data = Reimbursement::create($data);
            ActivityLogger::log(
                'reimbursement',
                'create',
                'Reimbursement baru dibuat',
                $data->no_reimbursement,
                'reimbursement',
                $data->id,
                ['status' => 0]
            );
            for ($i = 0; $i < count($request->id_kelompok); $i++) {
                $uploadedFiles = $this->getRowUploadedFiles($request, $i);
                $storedFiles = $this->storeUploadedFiles($uploadedFiles);
                $payload = [
                    'id_reimbursement' => $data->id,
                    'id_kelompok' => $request->id_kelompok[$i],
                    'note_kelompok' => $request->plain_kelompok[$i],
                    'catatan' => $request->keterangan_pengajuan[$i],
                    'nominal_pengajuan' => str_replace('.', '', $request->nominal_pengajuan[$i]),
                    'status_pencairan' => 0,
                ];

                $payload['file'] = $storedFiles[0] ?? '';

                $dt = ReimbursementDetail::create($payload);

                if ($this->attachmentTableReady() && !empty($storedFiles)) {
                    foreach ($storedFiles as $attachmentItem) {
                        $file = $attachmentItem['file'] ?? null;
                        $storedName = $attachmentItem['stored'] ?? '';
                        if (!$file instanceof UploadedFile || $storedName === '') {
                            continue;
                        }

                        ReimbursementAttachment::create(
                            $this->buildAttachmentPayload($data->id, 'reimbursement_details', (int) $dt->id, $storedName, $file)
                        );
                    }
                }
            }

            DB::commit();
            return redirect()
                ->back()
                ->with(['success' => 'Reimbursement Berhasil Diajukan']);
        } catch (\Exception $e) {
            dd($e->getMessage() . " at line " . $e->getLine());
            DB::rollback();
            return redirect()
                ->back()
                ->withErrors(['Error ' . $e->getMessage()]);
        } catch (\Throwable $e) {
            dd($e->getMessage() . " at line " . $e->getLine());

            DB::rollback();
            return redirect()
                ->back()
                ->withErrors(['Error ' . $e->getMessage()]);
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        //
        $data = Reimbursement::find($id);

        return view('reimbursement.detail', [
            'data' => $data,
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        //
    }

    function approve(Request $requset, $id)
    {
        $data = Reimbursement::find($id);
        
        $cek_type  = DB::select( "SELECT reimbursement_type FROM reimbursement WHERE id=?", [$id])['0']->reimbursement_type;
        
        if($cek_type==1) {
            $direct = "/reimbursement-driver/";
        } else if($cek_type==2) {
            $direct = "/reimbursement-travel/";
        } else {
            $direct = "/reimbursement-entertaiment/";
        }
        
        if (!$data) {
            return redirect()
                ->back()
                ->withErrors(['Reimbursement tidak ditemukan']);
        }

        $approver = auth()->user();
        $isSuperadmin = in_array($approver->jabatan, ['superadmin', 'admin'], true);
        if ((int) $approver->id === (int) $data->id_user && !$isSuperadmin) {
            return redirect()
                ->back()
                ->withErrors(['Anda tidak dapat menyetujui atau menolak pengajuan reimbursement yang Anda buat sendiri.']);
        }
        $nama_approval = ucfirst($approver->name);
        $applicantName = $data->applicantDisplayName();
        if ($approver->jabatan == 'Direktur Operasional' || ($isSuperadmin && (int) $data->status === 0)) {
            $level = 'Head Department';
        } else if (($approver->jabatan == 'Finance' || $approver->jabatan == 'HR' || $approver->jabatan == 'HR GA' || $isSuperadmin) && (int) $data->status === 1) {
            $level = 'HR GA';
        } else if ($approver->jabatan === 'Finance Supervisor' && (int) $data->status === 2) {
            $level = 'Finance Supervisor';
        } else if (in_array($approver->jabatan, ['Owner', 'Finance Manager', 'superadmin', 'admin'], true) && (int) $data->status === 11) {
            $level = 'Finance Manager';
        } else if (($approver->jabatan == 'Owner' || $approver->jabatan == 'Finance Supervisor' || $isSuperadmin) && (int) $data->status === 2) {
            $level = 'Finance';
        } else {
            $level = 'Finance';
        }

        $processed = false;
        if ($data->status == 0 && (
            ($approver->jabatan == 'Direktur Operasional' && $approver->isHeadDeptApproverForSubmitter((int) $data->id_user))
            || $isSuperadmin
        )) {
            $processed = true;
            $data->update([
                'status' => 1,
                'mengetahui_op' => $approver->name,
            ]);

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
                        "* telah diterima oleh *" .
                        $nama_approval .
                        " (".$level.")* .\n\nSaat ini sedang menunggu Proses Verifikasi oleh HR GA.\n\nTerima kasih.
                           \n\nKlik untuk melihat detail pengajuan : " .
                        url(''.$direct.'' . $data->id),
                ])
                ->post();

            $hr_ga = DB::select("SELECT * FROM users WHERE jabatan='Finance'");

            foreach($hr_ga as $row) {

                $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($row->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $row->name .
                            "*,\n\nPengajuan reimbursement nama *" .
                            $applicantName .
                            "* dengan nomor *" .
                            $data->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($data->nominal_pengajuan, 0, ',', '.') .
                            "* telah diterima oleh Head Department.\n\nSaat ini sedang menunggu Proses Verifikasi Anda.\n\nTerima kasih.
                             \n\nKlik untuk melihat detail pengajuan : " .
                            url(''.$direct.'' . $data->id),
                    ])
                    ->post();

            }

            
        } elseif ($data->status == 1 && in_array($approver->jabatan, ['Finance', 'HR', 'HR GA', 'superadmin', 'admin'], true)) {
            $processed = true;
            $data->update([
                'status' => 2,
                'mengetahui_finance' => $approver->name,
            ]);

            if ((int) $cek_type === 1) {
                app(DriverReimbursementController::class)->notifyDriverHrGaApproved($data->fresh(), $nama_approval);
            } else {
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
                            "* telah diterima oleh *" .
                            $nama_approval .
                            " (".$level.")* .\n\n" .
                            ReimbursementWaMessage::waitingVerificationBy('Finance Supervisor') .
                            "\n\nTerima kasih.
                           \n\nKlik untuk melihat detail pengajuan : " .
                            url(''.$direct.'' . $data->id),
                    ])
                    ->post();

                $nextApprovers = in_array((int) $cek_type, [2, 3], true)
                    ? DB::select("SELECT * FROM users WHERE jabatan='Finance Supervisor'")
                    : DB::select("SELECT * FROM users WHERE jabatan='Owner'");

                foreach ($nextApprovers as $row) {
                    if (empty($row->phoneNumber)) {
                        continue;
                    }
                    $curl = \Curl::to('https://api.fonnte.com/send')
                        ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                        ->withData([
                            'target' => FonnteMessenger::normalizePhone($row->phoneNumber),
                            'message' =>
                                "Hai *" .
                                $row->name .
                                "*,\n\nPengajuan reimbursement nama *" .
                                $applicantName .
                                "* dengan nomor *" .
                                $data->no_reimbursement .
                                "* sebesar *Rp " .
                                number_format($data->nominal_pengajuan, 0, ',', '.') .
                                "* telah diterima oleh HR GA.\n\n" .
                                ReimbursementWaMessage::waitingYourVerification('Finance Supervisor') .
                                "\n\nTerima kasih.
                             \n\nKlik untuk melihat detail pengajuan : " .
                                url(''.$direct.'' . $data->id),
                        ])
                        ->post();
                }
            }
        } elseif ((int) $data->status === 2 && in_array((int) $cek_type, [1, 2, 3], true) && $approver->jabatan === 'Finance Supervisor') {
            $processed = true;
            $data->update([
                'status' => 11,
                'menyetujui_finance_supervisor' => $approver->name,
            ]);

            $user = \App\User::where('id', $data->id_user)->first();
            if ($user && $user->phoneNumber) {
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
                            "* telah disetujui oleh *" .
                            $nama_approval .
                            " (Finance Supervisor)*.\n\nSaat ini menunggu verifikasi Finance Manager sebelum proses settlement.\n\nTerima kasih.
                \n\nKlik untuk melihat detail pengajuan : " .
                            url(''.$direct.'' . $data->id),
                    ])
                    ->post();
            }

            $financeManagers = User::financeManagerNotificationRecipients();
            foreach ($financeManagers as $row) {
                if (empty($row->phoneNumber)) {
                    continue;
                }
                $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($row->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $row->name .
                            "*,\n\nPengajuan reimbursement nama *" .
                            $applicantName .
                            "* dengan nomor *" .
                            $data->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($data->nominal_pengajuan, 0, ',', '.') .
                            "* telah disetujui Finance Supervisor.\n\nMenunggu verifikasi Anda sebelum proses settlement.\n\nTerima kasih.
                             \n\nKlik untuk melihat detail pengajuan : " .
                            url(''.$direct.'' . $data->id),
                    ])
                    ->post();
            }
        } elseif ((int) $data->status === 2 && in_array((int) $cek_type, [1, 2, 3], true) && in_array($approver->jabatan, ['Owner', 'superadmin', 'admin'], true)) {
            $processed = true;
            $data->update([
                'status' => 3,
                'mengetahui_owner' => $approver->name,
            ]);

            $user = \App\User::where('id', $data->id_user)->first();
            if ($user && $user->phoneNumber) {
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
                            "* telah disetujui oleh *" .
                            $nama_approval .
                            " (".$level.")*.\n\nSaat ini sedang menunggu Proses Pencairan oleh Finance.\n\nTerima kasih.
                \n\nKlik untuk melihat detail pengajuan : " .
                            url(''.$direct.'' . $data->id),
                    ])
                    ->post();
            }

            $finance = DB::select("SELECT * FROM users WHERE jabatan='Owner'");
            foreach ($finance as $row) {
                if (empty($row->phoneNumber)) {
                    continue;
                }
                $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($row->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $row->name .
                            "*,\n\nPengajuan reimbursement nama *" .
                            $applicantName .
                            "* dengan nomor *" .
                            $data->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($data->nominal_pengajuan, 0, ',', '.') .
                            "* telah disetujui oleh Finance.\n\nSilahkan lakukan proses Pencairan\n\nTerima kasih.
                             \n\nKlik untuk melihat detail pengajuan : " .
                            url(''.$direct.'' . $data->id),
                    ])
                    ->post();
            }
        } elseif ((int) $data->status === 11 && in_array((int) $cek_type, [1, 2, 3], true) && in_array($approver->jabatan, ['Finance Manager', 'Owner', 'superadmin', 'admin'], true)) {
            $processed = true;
            $data->update([
                'status' => 3,
                'mengetahui_owner' => $approver->name,
            ]);

            $user = \App\User::where('id', $data->id_user)->first();
            if ($user && $user->phoneNumber) {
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
                            "* telah disetujui oleh *" .
                            $nama_approval .
                            " (".$level.")*.\n\nSaat ini sedang menunggu Proses Pencairan oleh Finance.\n\nTerima kasih.
                \n\nKlik untuk melihat detail pengajuan : " .
                            url(''.$direct.'' . $data->id),
                    ])
                    ->post();
            }

            $finance = DB::select("SELECT * FROM users WHERE jabatan='Owner'");
            foreach ($finance as $row) {
                if (empty($row->phoneNumber)) {
                    continue;
                }
                $curl = \Curl::to('https://api.fonnte.com/send')
                    ->withHeaders(['Authorization: ' . config('services.fonnte.token')])
                    ->withData([
                        'target' => FonnteMessenger::normalizePhone($row->phoneNumber),
                        'message' =>
                            "Hai *" .
                            $row->name .
                            "*,\n\nPengajuan reimbursement nama *" .
                            $applicantName .
                            "* dengan nomor *" .
                            $data->no_reimbursement .
                            "* sebesar *Rp " .
                            number_format($data->nominal_pengajuan, 0, ',', '.') .
                            "* telah disetujui oleh Finance Manager.\n\nSaat ini sedang menunggu proses pencairan.\n\nTerima kasih.
                             \n\nKlik untuk melihat detail pengajuan : " .
                            url(''.$direct.'' . $data->id),
                    ])
                    ->post();
            }
        }
        if ($processed) {
            ActivityLogger::log(
                $this->resolveReimbursementModule($data->reimbursement_type),
                'approve',
                'Reimbursement disetujui',
                $data->no_reimbursement,
                'reimbursement',
                $data->id,
                ['status' => $data->status]
            );
            return redirect()
                ->back()
                ->with(['success' => "Berhasil disetujui"]);
        }

        return redirect()
            ->back()
            ->withErrors(['Tidak dapat memproses approval: periksa peran Anda dan status klaim.']);
    }

    function reject(Request $request, $id)
    {        
        
        $data = Reimbursement::find($id);
        $cek_type  = DB::select( "SELECT reimbursement_type FROM reimbursement WHERE id=?", [$id])['0']->reimbursement_type;
        
        if($cek_type==1) {
            $direct = "/reimbursement-driver/";
        } else if($cek_type==2) {
            $direct = "/reimbursement-travel/";
        } else {
            $direct = "/reimbursement-entertaiment/";
        }

        if (!$data) {
            return redirect()
                ->back()
                ->withErrors(['Reimbursement tidak ditemukan']);
        }

        if ((int) auth()->id() === (int) $data->id_user && !in_array(auth()->user()->jabatan, ['superadmin', 'admin'], true)) {
            return redirect()
                ->back()
                ->withErrors(['Anda tidak dapat menolak pengajuan reimbursement yang Anda buat sendiri melalui alur verifikator.']);
        }

        $user = auth()->user();
        if ((int) $data->status === 0
            && $user->jabatan === 'Direktur Operasional'
            && !$user->isHeadDeptApproverForSubmitter((int) $data->id_user)) {
            return redirect()
                ->back()
                ->withErrors(['Anda bukan Head Department yang ditunjuk untuk pengajuan ini.']);
        }
        

        $data->update([
            'status' => 9,
            'reject_reason' => $request->reason,
            'reject_by' => $user->id,
        ]);
        ActivityLogger::log(
            $this->resolveReimbursementModule($data->reimbursement_type),
            'reject',
            'Reimbursement ditolak',
            $data->no_reimbursement,
            'reimbursement',
            $data->id,
            ['status' => 9, 'reason' => $request->reason]
        );

        $nama_penolak = ucfirst(auth()->user()->name);
        if (auth()->user()->jabatan=='Direktur Operasional') {
            $level = 'Head Department';
        } else if (in_array(auth()->user()->jabatan, ['Finance', 'HR', 'HR GA'], true)) {
            $level = 'HR GA';
        } else if (auth()->user()->jabatan=='Finance Manager') {
            $level = 'Finance Manager';
        } else if (auth()->user()->jabatan=='Owner' || auth()->user()->jabatan=='Finance Supervisor') {
            $level = 'Finance';
        } else {
            $level = 'Finance';
        }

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
                    "* telah ditolak oleh *" .
                    $nama_penolak .
                    " (".$level.")* .\n\nSilahkan cek kembali pengajuan Anda untuk lebih detail.\n\nTerima kasih.
\n\nKlik untuk melihat detail pengajuan : " .
                    url(''.$direct.'' . $data->id),
            ])
            ->post();

       
        return redirect()
            ->back()
            ->with(['success' => "Reimbursement Rejected"]);
    }

    /**
     * Superadmin-only: move an already-approved claim back to an earlier
     * approval step (see App\Support\ApprovalRollback for the allowed steps and
     * which approver columns get blanked). A paid claim (status 5) is not
     * handled here -- use PencairanReimbursementController::resetSettlement first.
     */
    public function rollback(Request $request, $id)
    {
        $user = auth()->user();
        if (!JabatanClassifier::canRollbackApproval($user->jabatan)) {
            return redirect()
                ->back()
                ->withErrors(['Hanya superadmin yang dapat melakukan rollback approval.']);
        }

        $request->validate([
            'target_status' => 'required|integer',
            'reason' => 'required|string|max:255',
        ], [
            'target_status.required' => 'Pilih step tujuan rollback.',
            'reason.required' => 'Alasan rollback wajib diisi.',
            'reason.max' => 'Alasan rollback maksimal 255 karakter.',
        ]);

        $data = Reimbursement::find($id);
        if (!$data) {
            return redirect()
                ->back()
                ->withErrors(['Reimbursement tidak ditemukan']);
        }

        $fromStatus = (int) $data->status;
        $target = (int) $request->input('target_status');
        $reason = trim((string) $request->input('reason'));

        if (!ApprovalRollback::canRollbackTo($fromStatus, $data->reimbursement_type, $data->menyetujui_finance_supervisor, $target)) {
            return redirect()
                ->back()
                ->withErrors(['Rollback ke step tersebut tidak diizinkan untuk status klaim saat ini.']);
        }

        // A claim at status 3 should never carry payout data; refuse rather than
        // leave half-paid state behind if it somehow does.
        if (!empty($data->tgl_pencairan) || in_array((string) $data->accurate_sync_status, ['pending', 'synced', 'failed'], true)) {
            return redirect()
                ->back()
                ->withErrors(['Klaim ini sudah memiliki data pencairan/sinkronisasi Accurate. Lakukan Reset Settlement terlebih dahulu.']);
        }

        DB::transaction(function () use ($data, $target) {
            $data->update(['status' => $target] + ApprovalRollback::columnsToReset($target));
        });

        ActivityLogger::log(
            $this->resolveReimbursementModule($data->reimbursement_type),
            'rollback',
            'Rollback approval dari ' . ApprovalRollback::label($fromStatus) . ' ke ' . ApprovalRollback::label($target),
            $data->no_reimbursement,
            'reimbursement',
            $data->id,
            ['from' => $fromStatus, 'to' => $target, 'reason' => $reason]
        );

        $data = $data->fresh();

        try {
            app(ApprovalReminderRepository::class)->restartAfterRollback($data);
        } catch (\Throwable $e) {
            \Log::warning('Approval reminder restart after rollback failed', [
                'reimbursement_id' => $data->id,
                'message' => $e->getMessage(),
            ]);
        }

        $this->notifyRollback($data, $fromStatus, $target, $reason, $user);

        return redirect()
            ->back()
            ->with(['success' => 'Approval dikembalikan ke step ' . ApprovalRollback::label($target)]);
    }

    /** Best-effort WhatsApp to the submitter and the approver(s) of the step the claim returned to. */
    private function notifyRollback($data, $fromStatus, $target, $reason, $actor)
    {
        try {
            $detailUrl = url($this->resolveDetailPath($data->reimbursement_type) . $data->id);
            $amount = number_format($data->nominal_pengajuan, 0, ',', '.');
            $targetLabel = ApprovalRollback::label($target);
            $context = ['reimbursement_id' => $data->id, 'action' => 'rollback'];

            $submitter = User::find($data->id_user);
            if ($submitter && $submitter->phoneNumber) {
                FonnteMessenger::send(
                    $submitter->phoneNumber,
                    "Hai *" . $submitter->name . "*,\n\nPengajuan reimbursement Anda dengan nomor *" . $data->no_reimbursement .
                    "* sebesar *Rp " . $amount . "* dikembalikan oleh *" . ucfirst($actor->name) .
                    " (Admin)* ke tahap verifikasi *" . $targetLabel . "*.\n\nAlasan: " . $reason .
                    "\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " . $detailUrl,
                    $context
                );
            }

            $applicantName = $data->applicantDisplayName();
            foreach ($this->rollbackTargetRecipients($data, $target) as $row) {
                if (empty($row->phoneNumber) || ($submitter && (int) $row->id === (int) $submitter->id)) {
                    continue;
                }
                FonnteMessenger::send(
                    $row->phoneNumber,
                    "Hai *" . $row->name . "*,\n\nPengajuan reimbursement nama *" . $applicantName . "* dengan nomor *" . $data->no_reimbursement .
                    "* sebesar *Rp " . $amount . "* dikembalikan ke tahap *" . $targetLabel .
                    "* oleh Admin.\n\nAlasan: " . $reason . "\n\nMohon verifikasi ulang.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : " . $detailUrl,
                    $context
                );
            }
        } catch (\Throwable $e) {
            \Log::warning('Rollback WhatsApp notification failed', [
                'reimbursement_id' => $data->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /** Who must approve again at $target (mirrors who is notified when a claim first reaches that step). */
    private function rollbackTargetRecipients($data, $target)
    {
        switch ((int) $target) {
            case ApprovalRollback::STATUS_PENDING_HEAD_DEPT:
                $submitter = User::find($data->id_user);
                $headDept = $submitter && $submitter->id_approval ? User::find($submitter->id_approval) : null;
                return $headDept ? collect([$headDept]) : collect();

            case ApprovalRollback::STATUS_PENDING_HR_GA:
                return User::where('jabatan', 'Finance')->get();

            case ApprovalRollback::STATUS_PENDING_FINANCE_SUPERVISOR:
                return User::where('jabatan', in_array((int) $data->reimbursement_type, [2, 3], true) ? 'Finance Supervisor' : 'Owner')->get();

            case ApprovalRollback::STATUS_PENDING_FINANCE_MANAGER:
                return User::financeManagerNotificationRecipients();
        }

        return collect();
    }

    private function resolveDetailPath($type)
    {
        if ((int) $type === 1) {
            return '/reimbursement-driver/';
        }
        if ((int) $type === 2) {
            return '/reimbursement-travel/';
        }

        return '/reimbursement-entertaiment/';
    }

    function listUser(Request $request)
    {
        $status = $request->status;
        $type = $request->reimbursement_type;

        if ($status == 'ALL') {
            $user = DB::select("SELECT users.id, users.name FROM reimbursement LEFT JOIN users ON users.id = reimbursement.id_user WHERE reimbursement_type=? GROUP BY users.id", [$type]);
        } else {
            $user = DB::select("SELECT users.id, users.name FROM reimbursement LEFT JOIN users ON users.id = reimbursement.id_user WHERE reimbursement_type=? AND status=? GROUP BY users.id", [$type, $status]);
        }

        return json_encode($user);
    }

    function listSettlement(Request $request)
    {
        $status = $request->status;
        $type = $request->reimbursement_type;

        $user = DB::table('reimbursement')
            ->leftJoin('users', 'users.id', '=', 'reimbursement.id_user')
            ->select('users.id', 'users.name')
            ->whereIn('reimbursement.status', [3, 5]);

        if (!empty($status) && $status !== 'ALL') {
            $user->where('reimbursement.status', $status);
        }

        if (!empty($type)) {
            $user->where('reimbursement.reimbursement_type', $type);
        }

        $user = $user->groupBy('users.id', 'users.name')->get();
        
        return json_encode($user);
    }
}
