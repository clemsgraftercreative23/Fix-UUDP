<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Reimbursement;
use App\User;
use App\ReimbursementDetail;
use App\ReimbursementMedical;
use App\ReimbursementMedicalExpense;
use App\ReimbursementAttachment;
use App\Master_project;
use App\Master_kelompok_kegiatan;
use App\Master_daftar_rencana;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use DB;
use App\Support\ActivityLogger;
use App\Support\ClaimAccess;
use App\Support\EvidenceUploadGuard;
use App\Support\JabatanClassifier;
class MedicalReimbursementController extends Controller
{

    public function __construct() {
        $this->middleware('auth');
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

    private function getUploadedFiles(Request $request): array
    {
        $files = [];

        $legacyFile = $request->file('file');
        if ($legacyFile instanceof UploadedFile) {
            $files[] = $legacyFile;
        }

        $legacyProof = $request->file('proof');
        if ($legacyProof instanceof UploadedFile) {
            $files[] = $legacyProof;
        }

        $batch = $request->file('attachments');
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
            'module' => 'medical',
            'detail_type' => $detailType,
            'detail_id' => $detailId,
            'file_name' => $storedFile,
            'original_name' => $originalName,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'created_by' => auth()->id(),
        ];
    }

    private function persistAttachments(int $reimbursementId, string $detailType, int $detailId, array $uploadedFiles): array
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

            $stored[] = $storedName;

            if ($this->attachmentTableReady()) {
                ReimbursementAttachment::create(
                    $this->buildAttachmentPayload($reimbursementId, $detailType, $detailId, $storedName, $file)
                );
            }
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
        if(request()->ajax())
        {

            $data = Reimbursement::leftJoin('master_project','reimbursement.id_project','master_project.id')
                        ->select('reimbursement.*','master_project.nama','master_project.no_project','master_project.keterangan')
                        ->where('reimbursement.reimbursement_type',4);

            if(JabatanClassifier::isEmployeeLike(auth()->user()->jabatan)) {
                $data = $data->where('reimbursement.id_user', auth()->user()->id);
            }

            if(isset($request->first) && $request->first != "") {
                $data = $data->where('reimbursement.date','>=',$request->first);
            }

            if(isset($request->last) && $request->last != "") {
                $data = $data->where('reimbursement.date','<=',$request->last);
            }

            if(isset($request->status) && $request->status != "" && $request->status != "ALL") {
                $data = $data->where('reimbursement.status',$request->status);
            }

            if(isset($request->driver) && $request->driver != "") {
                $data = $data->where('reimbursement.id_user','=',$request->driver);
            }

            $data = $data->orderBy('reimbursement.id', 'DESC');
            return datatables()->of($data)
            ->addColumn('action', function ($data) {
                if($data->status == 0 ){
                $button = '<button" class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                }elseif ($data->status == 1) {
                $button = '<button  class="view btn btn-success btn-sm">APPROVED Direktur Operasional</button>';
                } elseif ($data->status == 2) {
                $button = '<button   class="view btn btn-success btn-sm">APPROVED Financec</button>';
                } elseif ($data->status == 3) {
                $button = '<button  class=" view btn btn-success btn-sm">APPROVED Owner</button>';
                } elseif ($data->status == 4){
                    $button = '<button  class="view btn btn-danger btn-sm">TOLAK</button>';
                }elseif ($data->status == 5){
                    $button = '<button  class="view btn btn-success btn-sm">DICAIRKAN</button>';
                }
                $button .= '&nbsp;&nbsp;';

                return $button;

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
                return "<a href='".route('reimbursement-medical.show',$data->id)."'>".$data->no_reimbursement."</a>";
            })
            ->rawColumns(['action','nominal_pengajuan','no_reimbursement'])
            ->make(true);
        }

        return view('reimbursement-medical.index',[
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
        // Only a full match on tanggal + No Invoice + Nominal counts as a
        // duplicate (business decision, Sep 2026) -- date-only or
        // invoice-only reuse is not, on its own, a reason to block.
        $invoiceError = \App\Support\ReimbursementDuplicateGuard::rejectionMessageForInvoiceLine(
            \App\Support\DuplicateInvoiceChecker::normalizeNumber($request->no_invoice),
            (string) $request->date,
            \App\Support\ExchangeRateParser::parseFloat($request->total_pengajuan ?? '')
        );
        if ($invoiceError) {
            return redirect()->back()->withInput()->withErrors([$invoiceError]);
        }

        DB::beginTransaction();

        try {
            EvidenceUploadGuard::assertComplete($request);

            $data = [
                "id_user" => auth()->user()->id,
                "no_reimbursement" => "PENDING",
                "no_invoice" => \App\Support\DuplicateInvoiceChecker::normalizeNumber($request->no_invoice),
                "date" => $request->date,
                "reimbursement_department_id" => $request->reimbursement_department_id,
                "mengetahui_op" => "-",
                "mengetahui_finance" => "-",
                "mengetahui_owner" => "-",
                "nominal_pengajuan" => str_replace(".",'',$request->total_pengajuan),
                "status" => 0,
                "reimbursement_type" => 4,
                "created_by" => auth()->user()->name,
                "remark" => $request->remark_parent,
            ];
            $uploadedFiles = $this->getUploadedFiles($request);
            $storedFiles = [];
            foreach ($uploadedFiles as $file) {
                $storedName = $this->storeAttachmentFile($file);
                if ($storedName === '') {
                    continue;
                }
                $storedFiles[] = [
                    'file' => $file,
                    'stored' => $storedName,
                ];
            }

            $data['file'] = $storedFiles[0]['stored'] ?? '';
    
            $data = Reimbursement::create($data);
            $data->update(['no_reimbursement' => "UUPD-REIMBURSE-E-00".$data->id]);
            ActivityLogger::log(
                'reimbursement-medical',
                'create',
                'Reimbursement medical dibuat',
                $data->no_reimbursement,
                'reimbursement',
                $data->id,
                ['status' => 0]
            );

            if ($this->attachmentTableReady() && !empty($storedFiles)) {
                foreach ($storedFiles as $item) {
                    ReimbursementAttachment::create(
                        $this->buildAttachmentPayload($data->id, 'reimbursement_medical_header', 0, $item['stored'], $item['file'])
                    );
                }
            }

            $datas = [];
            foreach ($request->details as $key => $value) {
                if(($value) != null) {
                    $payload = $value;
                    $payload['reimbursement_id'] = $data->id;
                    $payload['patient_name'] = $request->patient_name;
                    $payload['diagnose'] = $request->diagnose;
                    $payload['status'] = $request->status_employee;
                    // unset()
                    $datas[] = $payload;
                    // dd($payload);
                    $dt = ReimbursementMedical::create($payload);
                }
            }
            
            foreach ($request->expenses as $key => $value) {
                if(($value) != null) {
                    $payload = $value;
                    $payload['reimbursement_id'] = $data->id;
                    $payload['amount'] = str_replace(".",'',$value['amount']);
                    $dt = ReimbursementMedicalExpense::create($payload);
                }
            }

//             $user = \App\User::where('id',$data->id_user)->first();
//             $curl = \Curl::to('https://api.fonnte.com/send')
//                         ->withHeaders([
//                             'Authorization: ' . config('services.fonnte.token')
//                         ])
//                         ->withData([
//                             'target' => $user->phoneNumber,
//                             'message' => "Hai *".$user->name."*,\n\nPengajuan reimbursement Anda dengan *".$data->no_reimbursement."* sebesar *Rp ".number_format($data->nominal_pengajuan,0,',','.')."* telah diterima.\n\nSaat ini sedang menunggu Proses Verifikasi oleh Direktur Operasional.\n\nTerima kasih.
// \n\nKlik untuk melihat detail pengajuan : ".url('/reimbursement-medical/'.$data->id)
//                         ])
//                         ->post();

//             $dirops = \App\User::where('jabatan','Direktur Operasional')->get();

//             foreach ($dirops as $value) {
                
//                 $curl = \Curl::to('https://api.fonnte.com/send')
//                         ->withHeaders([
//                             'Authorization: ' . config('services.fonnte.token')
//                         ])
//                         ->withData([
//                             'target' => $value->phoneNumber,
//                             'message' => "Hai *".$value->name."*,\n\nPengajuan reimbursement Anda dengan *".$data->no_reimbursement."* sebesar *Rp ".number_format($data->nominal_pengajuan,0,',','.')."* telah diterima.\n\nSaat ini sedang menunggu Proses Verifikasi Anda.\n\nTerima kasih.
// \n\nKlik untuk melihat detail pengajuan : ".url('/reimbursement-medical/'.$data->id)
//                         ])
//                         ->post();
    

//             }


            DB::commit();
            return redirect()->back()->with(['success' => 'Reimbursement Berhasil Diajukan']);

        } catch(\Illuminate\Validation\ValidationException $e) {
            DB::rollback();
            return redirect()->back()->withInput()->withErrors($e->validator);
        } catch(\Throwable $e) {
            DB::rollback();
            \Log::error('Medical reimbursement store failed', ['message' => $e->getMessage(), 'line' => $e->getLine(), 'user_id' => auth()->id()]);
            return redirect()->back()->withInput()->withErrors(['Error '.$e->getMessage()]);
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
        $data = ClaimAccess::findViewableOrAbort($id, 4);

        return view('reimbursement-medical.detail',[
            'data' => $data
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
            $data->update([
                'status' => 1,
                'mengetahui_op' => $user->name
            ]);
        } elseif($data->status == 1 && in_array($user->jabatan, ["Finance", "HR GA", "superadmin", "admin"], true)) {
            $data->update([
                'status' => 2,
                'mengetahui_finance' => $user->name
            ]);
        } elseif($data->status == 2 && in_array($user->jabatan, ["Owner", "superadmin", "admin"], true)) {
            $data->update([
                'status' => 3,
                'mengetahui_owner' => $user->name
            ]);
        }
        ActivityLogger::log(
            'reimbursement-medical',
            'approve',
            'Reimbursement medical disetujui',
            $data->no_reimbursement,
            'reimbursement',
            $data->id,
            ['status' => $data->status]
        );
        return redirect()->back()->with(['success' => "Berhasil disetujui"]);
    }
}
