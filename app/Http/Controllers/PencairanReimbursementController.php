<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Reimbursement;
use App\ReimbursementDetail;
use App\Master_project;
use App\Master_kelompok_kegiatan;
use App\Master_daftar_rencana;
use App\Kasbank;
use App\User;
use App\Support\FonnteMessenger;
use App\Support\EntertainmentTotal;
use App\Support\AccurateJournalDate;
use App\Support\AccurateSyncState;
use App\Support\ActivityLogger;
use App\Support\ClaimAccess;
use App\Support\JabatanClassifier;
use App\Support\SettlementAmounts;
use App\Services\Accurate\AccurateApiTokenClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
class PencairanReimbursementController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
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
                        ->leftJoin('users','reimbursement.id_user','users.id')
                        ->select('reimbursement.*','master_project.nama','master_project.no_project','master_project.keterangan', 'users.name')
                        ->whereIn('status', [3,5])
                        ->orderBy('reimbursement.created_at', 'desc');


            if (isset($request->first) && $request->first != "") {
                $data = $data->whereDate('reimbursement.created_at', '>=', $request->first);
            }

            if (isset($request->last) && $request->last != "") {
                $data = $data->whereDate('reimbursement.created_at', '<=', $request->last);
            }

            if (isset($request->status) && $request->status != "" && $request->status != "ALL") {
                $data = $data->where('reimbursement.status', $request->status);
            }

            if (isset($request->user_id) && $request->user_id != "") {
                $data = $data->where('reimbursement.id_user', '=', $request->user_id);
            }

            if (isset($request->type) && $request->type != "") {
                $data = $data->where('reimbursement.reimbursement_type', '=', $request->type);
            }

            if(JabatanClassifier::isEmployeeLike(auth()->user()->jabatan)) {
                $data = $data->where('reimbursement.id_user', auth()->user()->id);
            }


            $data = $data->orderBy('reimbursement.id', 'DESC');
            return datatables()->of($data)
            ->addColumn('action', function ($data) {
                $button = '';

                if($data->status == 0 ){
                $button = '<button" class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                }elseif ($data->status == 1) {
                $button = '<button  class="view btn btn-success btn-sm">APPROVED Direktur Operasional</button>';
                } elseif ($data->status == 2) {
                $button = '<button   class="view btn btn-success btn-sm">APPROVED Finance</button>';
                } elseif ($data->status == 3) {
                $button = '<button  class=" view btn btn-success btn-sm">PROCESS SETTLEMENT</button>';
                } elseif ($data->status == 4){
                    $button = '<button  class="view btn btn-danger btn-sm">TOLAK</button>';
                }elseif ($data->status == 5){
                    $button = '<button  class="view btn btn-success btn-sm">SETTLE</button>';
                }

                if ((int) $data->status === 5 && JabatanClassifier::canSyncAccurate(auth()->user()->jabatan)) {
                    $button .= '<div style="margin-top:6px;">';
                    $syncState = AccurateSyncState::of($data);
                    if ($syncState === 'synced') {
                        $button .= '<button type="button" class="btn btn-success btn-sm" disabled>Accurate Synced</button>';
                    } elseif ($syncState === AccurateSyncState::SYNCING) {
                        $button .= '<button type="button" class="btn btn-secondary btn-sm" disabled>Menyinkronkan...</button>';
                    } elseif ($syncState === AccurateSyncState::UNKNOWN) {
                        $button .= '<a href="' . route('pencairan-reimbursement.show', $data->id) . '" class="btn btn-danger btn-sm">Cek hasil sync</a>';
                    } else {
                        $button .= '<button type="button" class="btn btn-warning btn-sm js-open-sync-accurate" data-sync-url="' . route('pencairan-reimbursement.sync-accurate', $data->id) . '">Sync Accurate</button>';
                    }
                    $button .= '</div>';
                }

                return $button;

            })
            ->editColumn('no_project', function ($data) {
                if($data->id_project == null) {
                    return $data->remark;
                }
                return $data->no_project;
            })
            ->addColumn('nominal_pengajuan', function ($data) {
                $button ='';
                $button .= number_format($data->nominal_pengajuan,0, ',' , '.');
                return $button;
            })
            ->editColumn('no_reimbursement', function ($data) {
                return "<a href='".route('pencairan-reimbursement.show',$data->id)."'>".$data->no_reimbursement."</a>";
            })
            ->editColumn('reimbursement_type', function ($data) {                $type = '';
                if($data->reimbursement_type == 1 ){
                $type = 'DRIVER';
                }elseif ($data->reimbursement_type == 2) {
                $type = 'TRAVEL';
                } elseif ($data->reimbursement_type == 3) {
                $type = 'ENTERTAINMENT';
                } 
                
                $type .= '&nbsp;&nbsp;';

                return $type;
            })
            ->rawColumns(['action','nominal_pengajuan','no_reimbursement', 'reimbursement_type'])
            ->make(true);
        }

        return view('pencairan-reimbursement.index',[
            'project' => Master_project::get(),
            'kelompok' => Master_kelompok_kegiatan::get(),
            'daftar' => Master_daftar_rencana::get(),
        ]);
    }

    
    public function show($id)
    {
        $data = ClaimAccess::findViewableOrAbort($id);
        $kasbank = Kasbank::get();
        $user = User::find($data->id_user);
        $empNo = $user->idKaryawan ?? '';
        
        if($data->reimbursement_type==1) {
            $cek  = DB::select( "SELECT total_bdc,total_cash, allowance_cash, metode_allowance, metode_cash FROM reimbursement WHERE id = ?", [$id]);
            $cek  = DB::select( "SELECT total_bdc,total_cash, metode_cash, metode_fleet, total_fleet FROM reimbursement WHERE id = ?", [$id]);

            $cekRow = $cek[0] ?? null;
            $cash = $cekRow->total_cash ?? 0;
            $metode_cash_ = $cekRow->metode_cash ?? null;
            $metode_fleet_ = $cekRow->metode_fleet ?? null;
            if ($metode_cash_ == null) {
                $metode_cash = "";
                $metode_fleet = "";
            } else {
                $cashMethodRow = DB::table('listkasbank')->where('kode_kasbank', $metode_cash_)->first();
                $fleetMethodRow = DB::table('listkasbank')->where('kode_kasbank', $metode_fleet_)->first();
                $metode_cash = $cashMethodRow->nama_list ?? "";
                $metode_fleet = $fleetMethodRow->nama_list ?? "";
            }

            $cash  = SettlementAmounts::driver($data, 'Cash');
            $fleet  = SettlementAmounts::driver($data, 'Fleet');
			
            return view('pencairan-reimbursement.detail',[
                'data' => $data,
                'kasbank' => $kasbank,
                'metode_cash' => $metode_cash,
                'metode_fleet' => $metode_fleet,
                'cash' => $cash,
                'fleet' => $fleet,
                'empNo' => $empNo,
            ]);    
        } else if($data->reimbursement_type==2) {
            $detail  = DB::select( "SELECT * FROM reimbursement_travel WHERE reimbursement_id = ?", [$id]);
            $cek  = DB::select( "SELECT total_bdc,total_cash, allowance_cash, metode_allowance, metode_cash FROM reimbursement WHERE id = ?", [$id]);
            $cekRow = $cek[0] ?? null;
            // $bdc = $cek['0']->total_bdc;
            // $cash = $cek['0']->total_cash;
            // $allowance = $cek['0']->allowance_cash;
            $bdc  = DB::select( "SELECT SUM(idr_rate) AS bdc FROM reimbursement_travel LEFT JOIN reimbursement_travel_details ON reimbursement_travel.id = reimbursement_travel_details.reimbursement_travel_id WHERE reimbursement_travel.reimbursement_id = ? AND reimbursement_travel_details.status='1' AND payment_type='BDC'", [$id])['0']->bdc;
            $cash  = DB::select( "SELECT SUM(idr_rate) AS cash FROM reimbursement_travel LEFT JOIN reimbursement_travel_details ON reimbursement_travel.id = reimbursement_travel_details.reimbursement_travel_id WHERE reimbursement_travel.reimbursement_id = ? AND reimbursement_travel_details.status='1' AND payment_type='Cash'", [$id])['0']->cash;
            $allowance  = DB::select( "SELECT SUM(allowance) AS allowance FROM reimbursement_travel WHERE reimbursement_id = ?", [$id])['0']->allowance;
            

            $metode_cash_ = $cekRow->metode_cash ?? null;
            if ($metode_cash_ == null) {
                $metode_cash = "";
            } else {
                $cashMethodRow = DB::table('listkasbank')->where('kode_kasbank', $metode_cash_)->first();
                $metode_cash = $cashMethodRow->nama_list ?? "";
            }

            $metode_allowance_ = $cekRow->metode_allowance ?? null;
            if ($metode_allowance_ == null) {
                $metode_allowance = "";
            } else {
                $allowanceMethodRow = DB::table('listkasbank')->where('kode_kasbank', $metode_allowance_)->first();
                $metode_allowance = $allowanceMethodRow->nama_list ?? "";
            }

            // $metode_allowance_ = $cek['0']->metode_allowance;
            // $metode_cash_ = $cek['0']->metode_cash;
            // $metode_allowance = DB::select( DB::raw("SELECT nama_list FROM listkasbank WHERE kode_kasbank = '$metode_allowance_'"))['0']->nama_list;
            // $metode_cash = DB::select( DB::raw("SELECT nama_list FROM listkasbank WHERE kode_kasbank = '$metode_cash_'"))['0']->nama_list;


            $data = Reimbursement::with([
                'user',
                'rates',
                'travels.tripType',
                'travels.hotelCondition',
                'travels.details.costType',
            ])->find($id);
            return view('pencairan-reimbursement.detail_travel',[
                'data' => $data,
                'kasbank' => $kasbank,
                'detail' => $detail,
                'bdc' => $bdc,
                'cash' => $cash,
                'allowance' => $allowance,
                'metode_allowance' => $metode_allowance,
                'metode_cash' => $metode_cash,
                'empNo' => $empNo,

            ]);    
        } else if($data->reimbursement_type==3) {
            $detailRowCount = EntertainmentTotal::detailRowCount((int) $id);
            $computed = EntertainmentTotal::computeForReimbursement((int) $id);
            if (
                EntertainmentTotal::shouldSyncStoredTotals((int) $data->nominal_pengajuan, $computed, $detailRowCount)
                && (
                    (int) $data->nominal_pengajuan !== (int) $computed['nominal_pengajuan']
                    || (int) ($data->total_bdc ?? 0) !== (int) $computed['total_bdc']
                    || (int) ($data->total_cash ?? 0) !== (int) $computed['total_cash']
                )
            ) {
                Reimbursement::whereId($id)->update($computed);
                $data->fill($computed);
            }

            $detail  = DB::select( "SELECT * FROM reimbursement_entertaiments WHERE reimbursement_id = ?", [$id]);

            $bdc = (int) ($data->total_bdc ?? $computed['total_bdc']);
            $cash = SettlementAmounts::entertainmentCash($data);
            $metode_cash_ = $data->metode_cash ?? null;
            if ($metode_cash_ == null) {
                $metode_cash = "";
            } else {
                $cashMethodRow = DB::table('listkasbank')->where('kode_kasbank', $metode_cash_)->first();
                $metode_cash = $cashMethodRow->nama_list ?? "";
            }
            


            return view('pencairan-reimbursement.detail_entertainment',[
                'data' => $data,
                'kasbank' => $kasbank,
                'detail' => $detail,
                'bdc' => $bdc,
                'cash' => $cash,
                'metode_cash' => $metode_cash,
                'empNo' => $empNo,
            ]);    
        }
        
    }

    
    public function update(Request $request, $id)
    {
        if (!JabatanClassifier::hasRole(auth()->user()->jabatan, ['Owner'])) {
            return redirect()->back()->withErrors(['Hanya Finance (Owner) atau Superadmin yang dapat memproses settlement.']);
        }

        DB::beginTransaction();
        try {
            $data = Reimbursement::whereKey($id)->lockForUpdate()->firstOrFail();
            if ((int) $data->status !== 3) {
                throw new \Exception('Hanya reimbursement yang sudah disetujui dan belum dicairkan yang dapat diproses settlement.');
            }
            $id_user = $data->id_user;
            $id_department = DB::table('users')->where('id', $id_user)->value('departmentId');
            if (empty($id_department) && !empty($data->reimbursement_department_id)) {
                $id_department = $data->reimbursement_department_id;
            }

            $nama_department = DB::table('departemen')->where('id', $id_department)->value('nama_departemen');
            if (empty($nama_department)) {
                throw new \Exception('Nama department tidak ditemukan. Silakan periksa master department terlebih dahulu.');
            }
            
            $cek_type = (int) $data->reimbursement_type;
            $accuratePayload = $this->buildAccuratePayloadForSettlement($data, $request, $nama_department);

            // (string): kolom ini NOT NULL, dan tidak semua jenis klaim mengisinya di form.
            if($cek_type==1) {

                $data->update([
                    'status' => 5,
                    'tgl_pencairan' => date('Y-m-d H:i:s'),
                    'metode_allowance' => (string) $request->metode_allowance,
                    'metode_cash' => $request->metode_cash,
                    'sumber' => (string) $request->sumber,
                    'penerima' => (string) $request->penerima,
                    'bank' => (string) $request->bank,
                    'no_rek' => (string) $request->no_rek,
                    'akun_perkiraan' => $request->akun_perkiraan,
                    'metode_fleet' => $request->metode_fleet,
                    'akun_perkiraan_fleet' => $request->akun_perkiraan_fleet,
                    'penerima_fleet' => $request->penerima_fleet,
                    'bank_fleet' => $request->bank_fleet,
                    'no_rek_fleet' => $request->no_rek_fleet,
                    'total_fleet' => SettlementAmounts::driver($data, 'Fleet'),
                    'total_cash' => SettlementAmounts::driver($data, 'Cash'),
                    'accurate_payload_json' => $accuratePayload ? json_encode($accuratePayload, JSON_UNESCAPED_SLASHES) : null,
                    'accurate_synced_at' => null,
                    'accurate_sync_status' => $accuratePayload ? 'pending' : null,
                    'accurate_sync_message' => null,
                    'accurate_record_id' => null,
                    'accurate_record_no' => null,
                    'accurate_reversed_at' => null,
                ]);

            } else {
                $updatePayload = [
                    'status' => 5,
                    'tgl_pencairan' => date('Y-m-d H:i:s'),
                    'metode_allowance' => (string) $request->metode_allowance,
                    'metode_cash' => $request->metode_cash,
                    'sumber' => (string) $request->sumber,
                    'penerima' => (string) $request->penerima,
                    'bank' => (string) $request->bank,
                    'no_rek' => (string) $request->no_rek,
                    'akun_perkiraan' => $request->akun_perkiraan,
                    'accurate_payload_json' => $accuratePayload ? json_encode($accuratePayload, JSON_UNESCAPED_SLASHES) : null,
                    'accurate_synced_at' => null,
                    'accurate_sync_status' => $accuratePayload ? 'pending' : null,
                    'accurate_sync_message' => null,
                    'accurate_record_id' => null,
                    'accurate_record_no' => null,
                    'accurate_reversed_at' => null,
                ];

                if ($cek_type == 2) {
                    $updatePayload['metode_bdc'] = $request->metode_bdc;
                }

                $data->update($updatePayload);

            }

            DB::commit();
            $this->logSettlementActivity($data, 'settle', 'Settlement diproses', [
                'accurate_payload' => $accuratePayload,
            ]);

            $nama_approval = ucfirst(auth()->user()->name);

            if ($cek_type == 1) {
                $direct = '/reimbursement-driver';
            } elseif ($cek_type == 2) {
                $direct = '/reimbursement-travel';
            } else {
                $direct = '/reimbursement-entertaiment';
            }

            $user = User::where('id', $data->id_user)->first();
            if ($user) {
                $detailUrl = url($direct . '/' . $data->id);
                $message = 'Hai *' . $user->name . "*,\n\n"
                    . 'Pengajuan reimbursement Anda dengan nomor *' . $data->no_reimbursement . '* sebesar *Rp '
                    . number_format($data->nominal_pengajuan, 0, ',', '.')
                    . '* telah dicairkan oleh *' . $nama_approval . " (FINANCE)*.\n\n"
                    . "Terima kasih.\n\n"
                    . "Klik untuk melihat detail pengajuan:\n"
                    . $detailUrl;

                FonnteMessenger::send($user->phoneNumber, $message, [
                    'reimbursement_id' => $data->id,
                    'no_reimbursement' => $data->no_reimbursement,
                    'recipient_role' => 'submitter',
                    'event' => 'settled',
                ]);
            }

        return redirect()->back()->with(['success' => 'Data Berhasil Dicairkan']);

        } catch (\Throwable $th) {
            DB::rollback();

            return redirect()->back()->withErrors([$th->getMessage()]);            
        }
       

    }

    public function syncAccurate(Request $request, $id)
    {
        if (!JabatanClassifier::canSyncAccurate(auth()->user()->jabatan)) {
            return redirect()->back()->withErrors(['Hanya Owner atau Finance yang dapat melakukan sync Accurate.']);
        }

        $today = now()->startOfDay();
        try {
            $journalDate = AccurateJournalDate::resolve($request->input('tanggal_jurnal'), $today);
        } catch (\InvalidArgumentException $e) {
            return redirect()->back()->withErrors([$e->getMessage()]);
        }

        if (AccurateJournalDate::exceedsSyncDate($journalDate, $today)) {
            return redirect()->back()->withErrors(['Tanggal jurnal tidak boleh melebihi tanggal sync (hari ini).']);
        }

        $data = $this->changeSyncState($id, function (Reimbursement $data) use ($journalDate) {
            if ((int) $data->status !== 5) {
                return 'Reimbursement belum berstatus SETTLED.';
            }

            if ($data->accurate_sync_status === 'synced') {
                return 'Data ini sudah tersinkron ke Accurate.';
            }

            if ($blocked = AccurateSyncState::blockedReason($data)) {
                return $blocked;
            }

            $payload = json_decode($data->accurate_payload_json ?? '', true);
            if (!is_array($payload) || empty($payload['detailAccount'])) {
                return 'Payload Accurate belum tersedia. Hal ini biasanya terjadi karena total amounts kosong atau tidak valid saat settlement diproses. Silakan klik tombol "Reset Settlement" untuk kembali ke tahap settlement, kemudian pastikan semua nilai nominal sudah terisi dengan benar sebelum submit ulang.';
            }

            // Finance dapat memilih tanggal jurnal; override nilai transDate bawaan (waktu settlement) dengan pilihan tersebut.
            $payload['transDate'] = AccurateJournalDate::formatForAccurate($journalDate);

            return [
                'accurate_payload_json' => json_encode($payload, JSON_UNESCAPED_SLASHES),
                'accurate_sync_status' => AccurateSyncState::SYNCING,
                'accurate_sync_message' => null,
            ];
        });

        if (is_string($data)) {
            return redirect()->back()->withErrors([$data]);
        }

        try {
            $syncResult = $this->postAccurateJournal(json_decode($data->accurate_payload_json, true));

            if ($syncResult['success']) {
                $recordReference = \App\Support\AccurateOtherPaymentResponse::extractRecordReference($syncResult['raw']);

                $data->update([
                    'accurate_payload_json' => json_encode($syncResult['payload'], JSON_UNESCAPED_SLASHES),
                    'accurate_synced_at' => date('Y-m-d H:i:s'),
                    'accurate_sync_status' => 'synced',
                    'accurate_sync_message' => null,
                    'accurate_record_id' => $recordReference['id'],
                    'accurate_record_no' => $recordReference['no'],
                    'accurate_reversed_at' => null,
                ]);
            } elseif (!$syncResult['unknown']) {
                $data->update([
                    'accurate_sync_status' => 'failed',
                    'accurate_sync_message' => $syncResult['message'],
                ]);
            }
        } catch (\Throwable $th) {
            // Bisa terjadi setelah Accurate menerima pembayarannya, jadi jangan ditandai failed (nanti terkirim dua kali).
            $syncResult = ['success' => false, 'unknown' => true, 'message' => $th->getMessage()];
        }

        if ($syncResult['success']) {
            $this->logSettlementActivity($data, 'sync_accurate', 'Sinkronisasi Accurate berhasil', [
                'accurate_record_id' => $data->accurate_record_id,
                'accurate_record_no' => $data->accurate_record_no,
                'warning' => $syncResult['warning'],
            ]);

            return redirect()->back()->with(array_filter([
                'success' => 'Sinkronisasi Accurate berhasil.',
                'warning' => $syncResult['warning'],
            ]));
        }

        $this->logSettlementActivity($data, 'sync_accurate_failed', 'Sinkronisasi Accurate tidak berhasil', [
            'hasil_diketahui' => !$syncResult['unknown'],
            'message' => $syncResult['message'],
        ]);

        if ($syncResult['unknown']) {
            Reimbursement::whereKey($data->id)->update([
                'accurate_sync_status' => AccurateSyncState::UNKNOWN,
                'accurate_sync_message' => $syncResult['message'],
            ]);

            return redirect()->back()->withErrors([
                'Accurate tidak memberi jawaban yang pasti (' . $syncResult['message'] . '). Pembayaran mungkin sudah tercatat. '
                . 'Silakan cek di Accurate, lalu catat hasilnya di halaman detail sebelum sync ulang.',
            ]);
        }

        return redirect()->back()->withErrors([$syncResult['message']]);
    }

    public function resetSettlement($id)
    {
        if (!JabatanClassifier::canReverseAccurateSync(auth()->user()->jabatan)) {
            return redirect()->back()->withErrors(['Hanya Finance (Owner) atau Superadmin yang dapat mereset settlement.']);
        }

        $previous = [];

        try {
            $data = $this->changeSyncState($id, function (Reimbursement $data) use (&$previous) {
                if ((int) $data->status !== 5) {
                    return 'Hanya reimbursement dengan status SETTLED yang dapat direset.';
                }

                if ($data->accurate_sync_status === 'synced') {
                    return 'Data ini sudah tersinkron ke Accurate. Klik "Reverse Sync Accurate" terlebih dahulu sebelum mereset settlement, supaya entri di Accurate ikut dibatalkan dan tidak jadi data ganda.';
                }

                if ($blocked = AccurateSyncState::blockedReason($data)) {
                    return $blocked;
                }

                $previous = $data->only(['tgl_pencairan', 'accurate_sync_status', 'accurate_payload_json']);

                return [
                    'status' => 3, // Back to APPROVED_FINANCE
                    'tgl_pencairan' => null,
                    'accurate_payload_json' => null,
                    'accurate_synced_at' => null,
                    'accurate_sync_status' => null,
                    'accurate_sync_message' => null,
                    'accurate_record_id' => null,
                    'accurate_record_no' => null,
                    'accurate_reversed_at' => null,
                ];
            });
        } catch (\Illuminate\Database\QueryException $th) {
            return redirect()->back()->withErrors(['Gagal mereset settlement: ' . $th->getMessage()]);
        }

        if (is_string($data)) {
            return redirect()->back()->withErrors([$data]);
        }

        $this->logSettlementActivity($data, 'reset_settlement', 'Settlement direset', ['sebelumnya' => $previous]);

        return redirect()->back()->with(['success' => 'Settlement telah direset. Silakan lakukan settlement ulang dengan pastikan semua nominal sudah terisi dengan benar.']);
    }

    public function reverseAccurateSync($id)
    {
        $data = Reimbursement::findOrFail($id);

        if (!JabatanClassifier::canReverseAccurateSync(auth()->user()->jabatan)) {
            return redirect()->back()->withErrors(['Hanya Owner/Superadmin yang dapat mereverse sinkronisasi Accurate.']);
        }

        if ($data->accurate_sync_status !== 'synced') {
            return redirect()->back()->withErrors(['Hanya data yang berstatus Synced yang dapat direverse.']);
        }

        if (empty($data->accurate_record_id) && empty($data->accurate_record_no)) {
            return redirect()->back()->withErrors([
                'Data ini tersinkron sebelum fitur reverse tersedia sehingga tidak menyimpan ID Accurate-nya. '
                . 'Silakan reverse manual langsung di Accurate, lalu hubungi tim development untuk menyesuaikan status lokal.',
            ]);
        }

        try {
            $reverseResult = $this->deleteAccurateOtherPayment($data->accurate_record_id, $data->accurate_record_no);

            if (!($reverseResult['success'] ?? false)) {
                return redirect()->back()->withErrors(['Gagal reverse ke Accurate: ' . ($reverseResult['message'] ?? 'Unknown error')]);
            }

            $data->update([
                'accurate_sync_status' => 'reversed',
                'accurate_reversed_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $th) {
            return redirect()->back()->withErrors(['Gagal reverse ke Accurate: ' . $th->getMessage()]);
        }

        $this->logSettlementActivity($data, 'reverse_accurate', 'Sinkronisasi Accurate direverse', [
            'accurate_record_id' => $data->accurate_record_id,
            'accurate_record_no' => $data->accurate_record_no,
            'sudah_tidak_ada_di_accurate' => $reverseResult['already_gone'],
        ]);

        return redirect()->back()->with(['success' => $reverseResult['already_gone']
            ? 'Entri sudah tidak ada di Accurate. Status di sini ditandai sudah direverse.'
            : 'Sinkronisasi Accurate berhasil direverse.']);
    }

    /**
     * Jalan keluar dari status "unknown": Owner/Superadmin mengecek di Accurate,
     * lalu mencatat apakah pembayarannya sudah ada atau belum.
     */
    public function resolveAccurateSync(Request $request, $id)
    {
        if (!JabatanClassifier::canReverseAccurateSync(auth()->user()->jabatan)) {
            return redirect()->back()->withErrors(['Hanya Owner/Superadmin yang dapat mencatat hasil pengecekan Accurate.']);
        }

        $request->validate([
            'outcome' => 'required|in:missing,exists',
            'accurate_record_no' => 'nullable|string|max:100',
        ]);
        $exists = $request->input('outcome') === 'exists';

        $data = $this->changeSyncState($id, function (Reimbursement $data) use ($request, $exists) {
            if (AccurateSyncState::of($data) !== AccurateSyncState::UNKNOWN) {
                return 'Hasil sync data ini sudah jelas, tidak perlu dicatat manual.';
            }

            if (!$exists) {
                return [
                    'accurate_sync_status' => 'failed',
                    'accurate_sync_message' => 'Dicek manual: pembayaran belum ada di Accurate.',
                ];
            }

            return [
                'accurate_synced_at' => date('Y-m-d H:i:s'),
                'accurate_sync_status' => 'synced',
                'accurate_sync_message' => null,
                'accurate_record_id' => null,
                'accurate_record_no' => $request->input('accurate_record_no'),
                'accurate_reversed_at' => null,
            ];
        });

        if (is_string($data)) {
            return redirect()->back()->withErrors([$data]);
        }

        $this->logSettlementActivity($data, 'resolve_accurate', 'Hasil sync Accurate dicatat manual', [
            'sudah_ada_di_accurate' => $exists,
            'accurate_record_no' => $data->accurate_record_no,
        ]);

        return redirect()->back()->with(['success' => $exists
            ? 'Data ditandai sudah tersinkron ke Accurate.'
            : 'Data ditandai belum ada di Accurate. Silakan sync ulang.']);
    }

    /**
     * Baca, periksa, lalu ubah status sync di bawah satu row lock, supaya dua klik
     * bersamaan tidak bisa sama-sama lolos.
     *
     * @param callable $decide menerima Reimbursement; mengembalikan perubahan (array) atau pesan penolakan (string)
     * @return Reimbursement|string
     */
    private function changeSyncState($id, callable $decide)
    {
        return DB::transaction(function () use ($id, $decide) {
            $data = Reimbursement::whereKey($id)->lockForUpdate()->firstOrFail();
            $changes = $decide($data);

            if (is_string($changes)) {
                return $changes;
            }

            $data->update($changes);

            return $data;
        });
    }

    private function logSettlementActivity(Reimbursement $data, $action, $description, array $meta = [])
    {
        $modules = [1 => 'reimbursement-driver', 2 => 'reimbursement-travel', 3 => 'reimbursement-entertaiment'];

        ActivityLogger::log(
            $modules[(int) $data->reimbursement_type] ?? 'reimbursement',
            $action,
            $description,
            $data->no_reimbursement,
            'reimbursement',
            $data->id,
            $meta
        );
    }

    /**
     * Payload other-payment/save.do, atau null kalau tidak ada yang dijurnal (mis. semua BDC).
     * Nominal dari DB, hanya kode akun yang dari form.
     */
    private function buildAccuratePayloadForSettlement(Reimbursement $data, Request $request, $nama_department)
    {
        $description = $data->no_reimbursement . " - " . $data->remark;
        if ((int) $data->reimbursement_type === 2) {
            $description .= " (SETTLEMENT TRAVEL)";
        }

        $bankNo = '';
        $detailAccount = [];
        foreach ($this->settlementPayments($data, $request) as list($group, $amount, $accountNo, $method)) {
            if ($amount <= 0) {
                continue;
            }

            $accountNo = trim((string) $accountNo);
            $method = trim((string) $method);
            if ($accountNo === '') {
                throw new \Exception('Akun perkiraan untuk ' . $group . ' wajib diisi.');
            }
            if ($method === '') {
                throw new \Exception('Settlement method untuk ' . $group . ' wajib diisi.');
            }
            if ($bankNo !== '' && $bankNo !== $method) {
                throw new \Exception('Settlement method harus sama untuk semua bagian klaim ini, karena Accurate mencatat satu bank per pembayaran.');
            }

            $bankNo = $method;
            $detailAccount[] = [
                'accountNo' => $accountNo,
                'amount' => (float) $amount,
                'departmentName' => $nama_department,
            ];
        }

        if (empty($detailAccount)) {
            return null;
        }

        return [
            'bankNo' => $bankNo,
            'detailAccount' => $detailAccount,
            'transDate' => date('d/m/Y'),
            'description' => $description,
        ];
    }

    /** @return array<int, array{0: string, 1: int, 2: ?string, 3: ?string}> [grup, nominal, akun perkiraan, kas/bank] */
    private function settlementPayments(Reimbursement $data, Request $request)
    {
        $type = (int) $data->reimbursement_type;

        if ($type === 1) {
            return [
                ['CASH', SettlementAmounts::driver($data, 'Cash'), $request->akun_perkiraan, $request->metode_cash],
                ['FLEET', SettlementAmounts::driver($data, 'Fleet'), $request->akun_perkiraan_fleet, $request->metode_fleet],
            ];
        }

        if ($type !== 2) {
            return [['CASH', SettlementAmounts::entertainmentCash($data), $request->akun_perkiraan, $request->metode_cash]];
        }

        $accounts = [];
        foreach ((array) $request->input('breakdown_entries', []) as $entry) {
            $accounts[($entry['group'] ?? '') . '/' . ($entry['cost_key'] ?? '')] = $entry['account_no'] ?? '';
        }

        // BDC dikecualikan dari pembentukan jurnal Accurate.
        $amounts = SettlementAmounts::travel($data);
        $payments = [];
        foreach (['ALLOWANCE' => $request->metode_allowance, 'CASH' => $request->metode_cash] as $group => $method) {
            foreach ($amounts[$group] as $item) {
                $payments[] = [$group, $item['amount'], $accounts[$group . '/' . $item['key']] ?? '', $method];
            }
        }

        return $payments;
    }

    /**
     * @return array success, unknown (terkirim tapi hasilnya tidak pasti), message, dan kalau berhasil:
     *   raw, payload (yang benar-benar terkirim), warning
     */
    private function postAccurateJournal(array $payload)
    {
        $client = app(AccurateApiTokenClient::class);

        if (!$client->isConfigured()) {
            return [
                'success' => false,
                'unknown' => false,
                'message' => implode(' ', $client->configurationErrorMessages()),
            ];
        }

        $path = '/accurate/api/other-payment/save.do';
        $warning = null;
        $result = $client->request('POST', $path, json_encode($payload, JSON_UNESCAPED_SLASHES));

        if (!$result['ok'] && !$result['outcome_unknown'] && $this->isDepartmentMappingError($this->accurateErrorMessage($result))) {
            $warning = 'Departemen ditolak Accurate (' . $this->accurateErrorMessage($result) . '), jadi pembayaran tercatat TANPA departemen. Silakan lengkapi departemennya di Accurate.';
            $payload = $this->removeDepartmentNameFromPayload($payload);
            $result = $client->request('POST', $path, json_encode($payload, JSON_UNESCAPED_SLASHES));
        }

        if (!$result['ok']) {
            return [
                'success' => false,
                'unknown' => $result['outcome_unknown'],
                'message' => $this->accurateErrorMessage($result, 'Sync ke Accurate gagal.'),
            ];
        }

        return [
            'success' => true,
            'unknown' => false,
            'message' => 'ok',
            'raw' => $result['body'],
            'payload' => $payload,
            'warning' => $warning,
        ];
    }

    /** Pesan error dari Accurate ("d"/"message"), atau error koneksi, sebagai teks. */
    private function accurateErrorMessage(array $result, $default = '')
    {
        $decoded = json_decode($result['body'], true);

        if (is_array($decoded)) {
            $message = $decoded['d'] ?? $decoded['message'] ?? $default;
            if (is_array($message) && $message === array_filter($message, 'is_string')) {
                return implode(' ', $message);
            }

            return is_string($message) ? $message : json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($result['error'] !== null) {
            return $result['error'];
        }

        // Bukan JSON (mis. halaman error gateway): cukup kode HTTP-nya.
        return $default . ' HTTP ' . $result['status'];
    }

    private function isDepartmentMappingError($message)
    {
        return stripos($message, 'Departemen') !== false && $this->isNotFoundMessage($message);
    }

    private function isNotFoundMessage($message)
    {
        return stripos($message, 'tidak ditemukan') !== false || stripos($message, 'sudah dihapus') !== false;
    }

    /**
     * Deletes a previously-synced other-payment record from Accurate.
     * Per Accurate's API, /other-payment/delete.do accepts either an "id"
     * (Accurate's internal numeric id) or, as a documented alternative, a
     * "number" (the transaction number shown in Accurate's UI) - id is
     * preferred when we have it.
     */
    private function deleteAccurateOtherPayment(?string $recordId, ?string $recordNo)
    {
        $client = app(AccurateApiTokenClient::class);

        if (!$client->isConfigured()) {
            return [
                'success' => false,
                'message' => implode(' ', $client->configurationErrorMessages()),
            ];
        }

        $query = $recordId !== null && $recordId !== ''
            ? 'id=' . urlencode($recordId)
            : 'number=' . urlencode((string) $recordNo);

        $result = $client->request('DELETE', '/accurate/api/other-payment/delete.do?' . $query);

        if ($result['ok']) {
            return ['success' => true, 'message' => 'ok', 'already_gone' => false];
        }

        if ($result['outcome_unknown']) {
            return [
                'success' => false,
                'message' => 'Accurate tidak memberi jawaban yang pasti. Silakan klik Reverse sekali lagi: kalau entrinya sudah terhapus, status di sini akan ikut diperbarui.',
            ];
        }

        $message = $this->accurateErrorMessage($result, 'Reverse ke Accurate gagal.');
        if ($this->isNotFoundMessage($message)) {
            // Sudah terhapus: percobaan sebelumnya yang jawabannya hilang, atau dihapus langsung di Accurate.
            return ['success' => true, 'message' => $message, 'already_gone' => true];
        }

        return ['success' => false, 'message' => $message];
    }

    private function removeDepartmentNameFromPayload(array $payload)
    {
        if (!isset($payload['detailAccount']) || !is_array($payload['detailAccount'])) {
            return $payload;
        }

        foreach ($payload['detailAccount'] as $idx => $line) {
            if (is_array($line) && array_key_exists('departmentName', $line)) {
                unset($line['departmentName']);
                $payload['detailAccount'][$idx] = $line;
            }
        }

        return $payload;
    }

    public function exportSettlement(Request $request)
    {
        $data = Reimbursement::leftJoin('master_project', 'reimbursement.id_project', 'master_project.id')
                    ->leftJoin('users', 'reimbursement.id_user', 'users.id')
                    ->select('reimbursement.*', 'master_project.nama', 'master_project.no_project', 'master_project.keterangan', 'users.name')
                    ->whereIn('status', [3, 5])
                    ->orderBy('reimbursement.created_at', 'desc');

        if (JabatanClassifier::isEmployeeLike(auth()->user()->jabatan)) {
            $data = $data->where('reimbursement.id_user', auth()->user()->id);
        }

        if (isset($request->start) && $request->start != "") {
            $data = $data->whereDate('reimbursement.created_at', '>=', $request->start);
        }

        if (isset($request->end) && $request->end != "") {
            $data = $data->whereDate('reimbursement.created_at', '<=', $request->end);
        }

        if (isset($request->status) && $request->status != "" && $request->status != "ALL") {
            $data = $data->where('reimbursement.status', $request->status);
        }

        if (isset($request->user_id) && $request->user_id != "") {
            $data = $data->where('reimbursement.id_user', '=', $request->user_id);
        }

        if (isset($request->type) && $request->type != "") {
            $data = $data->where('reimbursement.reimbursement_type', '=', $request->type);
        }

        $data = $data->orderBy('reimbursement.id', 'DESC')->get();

        $data->loadMissing([
            'user',
            'department',
            'entertaiments',
            'drivers',
            'travels.details.costType',
        ]);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Settlement');
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        $applyTableStyle = function ($sheet, $startCol, $startRow, $endCol, $endRow, $headerRow = null) {
            $range = $startCol . $startRow . ':' . $endCol . $endRow;
            $sheet->getStyle($range)->applyFromArray([
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['rgb' => '666666'],
                    ],
                ],
            ]);

            if ($headerRow !== null) {
                $headerRange = $startCol . $headerRow . ':' . $endCol . $headerRow;                $sheet->getStyle($headerRange)->applyFromArray([
                    'font' => [
                        'bold' => true,
                        'color' => ['rgb' => '000000'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => 'D9EAD3'],
                    ],
                    'alignment' => [
                        'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                        'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
                    ],
                ]);
            }
        };

        $periodLine = (!empty($request->start) && !empty($request->end))
            ? $request->start . ' - ' . $request->end
            : '-';
        $exportedAt = now()->format('Y-m-d H:i');

        $sheet->setCellValue('A1', 'Settlement Reimbursement UUDP - Data Export');
        $sheet->setCellValue('A2', 'Periode filter: ' . $periodLine . ' | Diekspor: ' . $exportedAt);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
        $sheet->getStyle('A2')->getFont()->setSize(9)->getColor()->setRGB('4E5D6C');

        $headerRow = 4;
        $headers = [
            'No', 'Inquiry No', 'Apply Date', 'Inquiry By', 'Department', 'Status', 'Transaction Date',
            'Payment Type', 'Detail Date', 'Attendance', 'Position', 'Place', 'Guest', 'Amount',
            'Remark (Header)', 'Remark (Detail)', 'Watermark'
        ];
        $sheet->fromArray($headers, null, 'A' . $headerRow);

        $mapStatus = function ($status) {
            return ((int) $status === 5) ? 'SETTLED' : 'PROCESS SETTLEMENT';
        };

        $r = $headerRow + 1;
        $no = 1;

        // Isian karyawan ditulis sebagai teks, supaya "=..." tidak dijalankan Excel sebagai formula.
        $writeRow = function (array $values) use ($sheet, &$r) {
            foreach (array_values($values) as $i => $value) {
                if ($value !== '' && $value !== null) {
                    $sheet->setCellValueExplicitByColumnAndRow($i + 1, $r, $value, is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
            }
            $r++;
        };

        foreach ($data as $row) {
            $base = [
                $no,
                $row->no_reimbursement ?: '-',
                optional($row->created_at)->format('Y-m-d') ?: '-',
                optional($row->user)->name ?: '-',
                optional($row->department)->nama_departemen ?: '-',
                $mapStatus($row->status),
                $row->date ?: '-',
            ];
            $paidMark = ((int) $row->status === 5) ? 'PAID' : '';

            $lines = $this->settlementExportLines($row);
            if (empty($lines)) {
                $lines = [['', '', '', '', '', '', (float) $row->nominal_pengajuan, '']];
            }

            foreach ($lines as $line) {
                $remarkDetail = array_pop($line);
                $writeRow(array_merge($base, $line, [$row->remark ?: '', $remarkDetail, $paidMark]));
            }

            $no++;
        }

        if ($data->isEmpty()) {
            $sheet->setCellValue('A5', 'No data found for selected filter');
        }

        $endRow = max($headerRow, $r - 1);
        $applyTableStyle($sheet, 'A', $headerRow, 'Q', $endRow, $headerRow);
        if ($endRow > $headerRow) {
            $sheet->getStyle('N' . ($headerRow + 1) . ':N' . $endRow)->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle('Q' . ($headerRow + 1) . ':Q' . $endRow)->applyFromArray([
                'font' => [
                    'bold' => true,
                    'color' => ['rgb' => 'C62828'],
                ],
            ]);
        }

        foreach (range('A', 'Q') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($spreadsheet) {
            @ini_set('display_errors', '0');
            @ini_set('html_errors', '0');
            @error_reporting(E_ERROR | E_PARSE);

            while (ob_get_level() > 0) {
                @ob_end_clean();
            }

            $writer = new Xlsx($spreadsheet);
            $writer->setPreCalculateFormulas(false);
            $writer->save('php://output');
        }, 'Export_Settlement_Detail.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);

    }

    /** Baris rincian satu klaim: Payment Type, Detail Date, Attendance, Position, Place, Guest, Amount, Remark (Detail). */
    private function settlementExportLines(Reimbursement $row)
    {
        $lines = [];

        foreach ($row->entertaiments as $line) {
            $lines[] = [
                $line->payment_type ?: '', $line->date ?: '', $line->attendance ?: '', $line->position ?: '',
                $line->place ?: '', $line->guest ?: '', (float) ($line->amount ?? 0), $line->remark ?: '',
            ];
        }

        foreach ($row->drivers as $line) {
            $lines[] = [$line->payment_type ?: '', $row->date ?: '', '', '', '', '', (float) $line->subtotal, $line->remark ?: ''];
        }

        foreach ($row->travels as $day) {
            if ((float) $day->allowance > 0) {
                $lines[] = ['Cash', $day->date ?: '', '', '', '', '', (float) $day->allowance, 'Allowance'];
            }
            foreach ($day->details as $line) {
                $remark = implode(' - ', array_filter([optional($line->costType)->name, $line->remarks]));
                $lines[] = [$line->payment_type ?: '', $day->date ?: '', '', '', $line->destination ?: '', '', (float) $line->idr_rate, $remark];
            }
        }

        return $lines;
    }
}
