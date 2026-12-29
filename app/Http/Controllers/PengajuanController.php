<?php

namespace App\Http\Controllers;
use DB;
use Illuminate\Http\Request;
use DataTables;
use App\Pengajuan;
use App\Pencairan;
use App\Tmp;
use App\Listpengajuan;
use Auth;
use App\Support\ActivityLogger;
use App\Support\FonnteMessenger;

use App\Support\JabatanClassifier;
use App\Support\MonthRange;
use Illuminate\Http\Exceptions\HttpResponseException;
// use \Yajra\Datatables\Datatables;

class PengajuanController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */

     public function __construct()
     {
         $this->middleware('auth');
     }
    public function index(Request $request)
      {
          $project = DB::table('master_project')
          ->get();
          $kelompok = DB::table('master_kelompok_kegiatan')
          ->get();
          $daftar = DB::table('master_daftar_rencana')
          ->get();

          if(request()->ajax())
          {

            $jabatan = Auth::user()->jabatan;
            $id_user = Auth::user()->id;

                if(JabatanClassifier::isEmployeeLike($jabatan)){
                  $data = DB::table('pengajuan')
                  ->join('master_project','pengajuan.id_project','master_project.id')
                  ->select('pengajuan.*','master_project.nama','master_project.no_project','master_project.keterangan')
                  ->where('pengajuan.id_user', $id_user);
                  if(!empty($request->first) && !empty($request->last))
                              {
                                  $first = $request->first;
                                  $last = $request->last;
                                  list($from, $to) = MonthRange::between($first, $last);

                                $data = $data->whereBetween('pengajuan.created_at',[$from,$to]);

                              }

                  $data = $data->orderBy('pengajuan.id', 'DESC');
                  $data = $data->get();
                  return datatables()->of($data)->addColumn('action', function ($data) {
                    if($data->status == 0 ){
                    $button = '<button" class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                  }elseif ($data->status == 1) {
                    $button = '<button  class="view btn btn-primary btn-sm">PROSES</button>';
                  } elseif ($data->status == 2) {
                    $button = '<button   class="view btn btn-success btn-sm">APPROVED HR GA</button>';
                  } elseif ($data->status == 3) {
                    $button = '<button  class=" view btn btn-success btn-sm">APPROVED Finance Supervisor</button>';
                  } elseif ($data->status == 4) {
                    $button = '<button  class=" view btn btn-success btn-sm">APPROVED Owner</button>';
                  }
                  else {
                    $button = '<button  class="view btn btn-danger btn-sm">TOLAK</button>';
                  }
                    $button .= '&nbsp;&nbsp;';

                    return $button;

                  })
                  ->addColumn('total', function ($data) {
                    $button ='';
                      $button .= number_format($data->nominal_pengajuan,0, ',' , '.');
                    return $button;
                  })
                  ->rawColumns(['action','total'])
                  ->make(true);
                }elseif ($jabatan == 'Direktur Operasional') {
                  $data = DB::table('pengajuan')
                  ->join('master_project','pengajuan.id_project','master_project.id')
                  ->select('pengajuan.*','master_project.nama','master_project.no_project','master_project.keterangan')
                  ->where('pengajuan.status',0);
                  if(!empty($request->first) && !empty($request->last))
                              {
                                  $first = $request->first;
                                  $last = $request->last;
                                  list($from, $to) = MonthRange::between($first, $last);

                                $data = $data->whereBetween('pengajuan.created_at',[$from,$to]);

                              }

                  $data = $data->orderBy('pengajuan.id', 'DESC');
                  $data = $data->get();
                  return datatables()->of($data)->addColumn('action', function ($data) {
                    $button = '<button name="edit" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                    return $button;

                  })
                  ->addColumn('total', function ($data) {
                    $button ='';
                      $button .= number_format($data->nominal_pengajuan,0, ',' , '.');
                    return $button;
                  })
                  ->addColumn('total', function ($data) {
                    $button ='';
                      $button .= number_format($data->nominal_pengajuan,0, ',' , '.');
                    return $button;
                  })
                  ->rawColumns(['action','total'])
                  ->make(true);
                }elseif ($jabatan == 'Finance') {

                  $data = DB::table('pengajuan')
                  ->join('master_project','pengajuan.id_project','master_project.id')
                  ->select('pengajuan.*','master_project.nama','master_project.no_project','master_project.keterangan')
                  ->where('pengajuan.status',1);
                  if(!empty($request->first) && !empty($request->last))
                              {
                                  $first = $request->first;
                                  $last = $request->last;
                                  list($from, $to) = MonthRange::between($first, $last);

                                $data = $data->whereBetween('pengajuan.created_at',[$from,$to]);

                              }

                  $data = $data->orderBy('pengajuan.id', 'DESC');
                  $data = $data->get();
                  return datatables()->of($data)->addColumn('action', function ($data) {
                    if($data->status == 0 ){
                    $button = '<button  class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                  }elseif ($data->status == 1) {
                    $button = '<button  name="proses" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="proses view btn btn-primary btn-sm">PROSES</button>';
                  } elseif ($data->status == 2) {
                    $button = '<button   class="view btn btn-success btn-sm">APPROVED Finance</button>';
                  } elseif ($data->status == 3) {
                    $button = '<button  class=" view btn btn-success btn-sm">APPROVED Finance Supervisor</button>';
                  } elseif ($data->status == 4) {
                    $button = '<button  class=" view btn btn-success btn-sm">APPROVED Owner</button>';
                  }
                  else {
                    $button = '<button  class="view btn btn-danger btn-sm">TOLAK</button>';
                  }
                    $button .= '&nbsp;&nbsp;';

                    return $button;

                  })
                  ->addColumn('total', function ($data) {
                    $button ='';
                      $button .= number_format($data->nominal_pengajuan,0, ',' , '.');
                    return $button;
                  })
                  ->rawColumns(['action','total'])
                  ->make(true);

                  // code...
                }elseif ($jabatan == 'Finance Supervisor') {
                  $data = DB::table('pengajuan')
                  ->join('master_project','pengajuan.id_project','master_project.id')
                  ->select('pengajuan.*','master_project.nama','master_project.no_project','master_project.keterangan')
                  ->where('pengajuan.status',2);
                  if(!empty($request->first) && !empty($request->last))
                              {
                                  $first = $request->first;
                                  $last = $request->last;
                                  list($from, $to) = MonthRange::between($first, $last);

                                $data = $data->whereBetween('pengajuan.created_at',[$from,$to]);

                              }

                  $data = $data->orderBy('pengajuan.id', 'DESC');
                  $data = $data->get();
                  return datatables()->of($data)->addColumn('action', function ($data) {
                    if($data->status == 0 ){
                    $button = '<button  class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                  }elseif ($data->status == 1) {
                    $button = '<button  class="proses view btn btn-primary btn-sm">PROSES</button>';
                  } elseif ($data->status == 2) {
                    $button = '<button  name="prosesfs" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="prosesfs view btn btn-success btn-sm">APPROVED Finance</button>';
                  } elseif ($data->status == 3) {
                    $button = '<button  class=" view btn btn-success btn-sm">APPROVED Finance Supervisor</button>';
                  } elseif ($data->status == 4) {
                    $button = '<button  class=" view btn btn-success btn-sm">APPROVED Owner</button>';
                  }
                  else {
                    $button = '<button  class="view btn btn-danger btn-sm">TOLAK</button>';
                  }
                    $button .= '&nbsp;&nbsp;';

                    return $button;

                  })
                  ->addColumn('total', function ($data) {
                    $button ='';
                      $button .= number_format($data->nominal_pengajuan,0, ',' , '.');
                    return $button;
                  })
                  ->rawColumns(['action','total'])
                  ->make(true);
                }
                elseif ($jabatan == 'Owner') {
                  $data = DB::table('pengajuan')
                  ->join('master_project','pengajuan.id_project','master_project.id')
                  ->select('pengajuan.*','master_project.nama','master_project.no_project','master_project.keterangan')
                  ->where('pengajuan.status',3);
                  if(!empty($request->first) && !empty($request->last))
                              {
                                  $first = $request->first;
                                  $last = $request->last;
                                  list($from, $to) = MonthRange::between($first, $last);

                                $data = $data->whereBetween('pengajuan.created_at',[$from,$to]);

                              }

                  $data = $data->orderBy('pengajuan.id', 'DESC');
                  $data = $data->get();
                  return datatables()->of($data)->addColumn('action', function ($data) {
                    if($data->status == 0 ){
                    $button = '<button  class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                  }elseif ($data->status == 1) {
                    $button = '<button  class="proses view btn btn-primary btn-sm">PROSES</button>';
                  } elseif ($data->status == 2) {
                    $button = '<button  class="view btn btn-success btn-sm">APPROVED Finance</button>';
                  } elseif ($data->status == 3) {
                    $button = '<button  name="prosesowner" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="prosesowner view btn btn-success btn-sm">APPROVED Finance Supervisor</button>';
                  } elseif ($data->status == 4) {
                    $button = '<button  class=" view btn btn-success btn-sm">APPROVED Owner</button>';
                  }
                  else {
                    $button = '<button  class="view btn btn-danger btn-sm">TOLAK</button>';
                  }
                    $button .= '&nbsp;&nbsp;';

                    return $button;

                  })
                  ->addColumn('total', function ($data) {
                    $button ='';
                      $button .= number_format($data->nominal_pengajuan,0, ',' , '.');
                    return $button;
                  })
                  ->rawColumns(['action','total'])
                  ->make(true);
                }
                elseif (in_array($jabatan, ['superadmin', 'admin'], true)) {

                  $data = DB::table('pengajuan')
                  ->join('master_project','pengajuan.id_project','master_project.id')
                  ->select('pengajuan.*','master_project.nama','master_project.no_project','master_project.keterangan');
                  if(!empty($request->first) && !empty($request->last))
                              {
                                  $first = $request->first;
                                  $last = $request->last;
                                  list($from, $to) = MonthRange::between($first, $last);

                                $data = $data->whereBetween('pengajuan.created_at',[$from,$to]);

                              }

                  $data = $data->orderBy('pengajuan.id', 'DESC');
                  $data = $data->get();
                  return datatables()->of($data)
                  ->addColumn('action', function ($data) {
                    if($data->status == 0 ){
                    $button = '<button name="edit" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="edit view btn btn-secondary  btn-sm">PENDING</button>';
                  }elseif ($data->status == 1) {
                    $button = '<button  name="proses" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="proses view btn btn-primary btn-sm">PROSES</button>';
                  } elseif ($data->status == 2) {
                    $button = '<button  name="prosesfs" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="prosesfs view btn btn-success btn-sm">APPROVED Finance</button>';
                  } elseif ($data->status == 3) {
                    $button = '<button  name="prosesowner" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="prosesowner view btn btn-success btn-sm">APPROVED Finance Supervisor</button>';
                  } elseif ($data->status == 4) {
                    $button = '<button  class=" view btn btn-success btn-sm">APPROVED Owner</button>';
                  }
                  else {
                    $button = '<button  class="view btn btn-danger btn-sm">TOLAK</button>';
                  }
                    $button .= '&nbsp;&nbsp;';

                    return $button;

                  })
                  ->addColumn('total', function ($data) {
                    $button ='';
                      $button .= number_format($data->nominal_pengajuan,0, ',' , '.');
                    return $button;
                  })
                  ->rawColumns(['action','total'])
                  ->make(true);
                }

            }

          return view('pengajuan.index',['project' => $project, 'kelompok' => $kelompok, 'daftar' => $daftar ]);
      }

      public function proyek(request $request){
        $project = DB::table('master_project')
       ->where('no_project', 'like', $request->q.'%')
        ->get();
        return response()->json($project);
      }

      public function totalpengajuan(Request $request){
        $data = DB::table('pengajuan')
        ->join('master_project','pengajuan.id_project','master_project.id')
        ->select( DB::raw('SUM(pengajuan.nominal_pengajuan) as total'))
        ->where('pengajuan.status',4);
        if(!empty($request->first) && !empty($request->last))
                     {
                         $first = $request->first;
                         $last = $request->last;
                         list($from, $to) = MonthRange::between($first, $last);

                      $data = $data->whereBetween('pengajuan.created_at',[$from,$to]);

                     }
              $data = $data->get();

          $array = array();
          foreach ($data as $key) {
            $array[] = number_format( $key->total,0, ',' , '.');

          }

              return json_encode($array);

      }

      public function project($id)
      {
        $states = DB::table("master_project")
        ->where("id",$id)
        ->get();
        $total = DB::table("pengajuan")
        ->where("id_project",$id)
        ->count();

        return response()->json(['pro' => $states, 'max' => $total]);

      }
      public function searchkelompok($id){
        $states = DB::table("master_kelompok_kegiatan")
        ->join('budgetproject','master_kelompok_kegiatan.id_kelompok','budgetproject.id_kelompok')
        ->where("budgetproject.id_proyek",$id)
        ->pluck('master_kelompok_kegiatan.nama','master_kelompok_kegiatan.id_kelompok');
        return json_encode($states);
      }

      public function searchrencana($id, $project){
        $states = DB::table("master_daftar_rencana")
        ->join('budgetproject','master_daftar_rencana.id_daftar','budgetproject.id_daftar')
        ->where("budgetproject.id_kelompok",$id)
        ->where("budgetproject.id_proyek",$project)
        ->pluck('master_daftar_rencana.nama','master_daftar_rencana.id_daftar');
        return json_encode($states);
      }

      private function abortUnlessViewable($id)
      {
          abort_if(
              JabatanClassifier::isEmployeeLike(Auth::user()->jabatan)
              && !Pengajuan::whereKey($id)->where('id_user', Auth::id())->exists(),
              403
          );
      }

      public function edit($id)
      {
          $this->abortUnlessViewable($id);
          if(request()->ajax())
          {
              $data = DB::table("pengajuan")
                ->join('master_project','pengajuan.id_project','master_project.id')
                ->join('users','pengajuan.id_user','users.id')
                ->select('pengajuan.*','master_project.no_project','master_project.nama as nama_project','master_project.keterangan as keterangan_project','users.name as name_user','users.nik','users.jabatan')
                ->where("pengajuan.id",$id)
                ->get();
              return response()->json(['data' => $data]);
          }
      }

      public function detail($id){
        $this->abortUnlessViewable($id);
        $data = DB::table("list_pengajuan")
        ->join('master_kelompok_kegiatan','list_pengajuan.id_kelompok','master_kelompok_kegiatan.id_kelompok')
        ->join('master_daftar_rencana','list_pengajuan.id_daftar','master_daftar_rencana.id_daftar')
        ->select('list_pengajuan.id','list_pengajuan.limit','list_pengajuan.keterangan','list_pengajuan.nominal_pengajuan','master_kelompok_kegiatan.nama as nama_kelompok','master_daftar_rencana.nama as nama_daftar')
        ->where("list_pengajuan.id_pengajuan",$id)
        ->orderBy('list_pengajuan.id')
        ->get();
        $cou = DB::table("list_pengajuan")
        ->join('master_kelompok_kegiatan','list_pengajuan.id_kelompok','master_kelompok_kegiatan.id_kelompok')
        ->join('master_daftar_rencana','list_pengajuan.id_daftar','master_daftar_rencana.id_daftar')
        ->select('list_pengajuan.limit','list_pengajuan.keterangan','list_pengajuan.nominal_pengajuan','master_kelompok_kegiatan.nama as nama_kelompok','master_daftar_rencana.nama as nama_daftar')
        ->where("list_pengajuan.id_pengajuan",$id)
        ->count();
        return response()->json(['hasil' => $data, 'cek' => $cou]);
      }

      public function searchbudget($project, $kelompok, $daftar, $kd){
        $lu = DB::table("tmp_pengajuan")
        ->where("kd_list",$kd)
        ->where("id_proyek",$project)
        ->where("id_kelompok",$kelompok)
        ->where("id_daftar",$daftar)
        ->count();

        if($lu != 0){
          $states = DB::table("tmp_pengajuan")
          ->where("kd_list",$kd)
          ->where("id_proyek",$project)
          ->where("id_kelompok",$kelompok)
          ->where("id_daftar",$daftar)
          ->orderBy("id","DESC")
          ->pluck('limit','id');
        }else {
          $states = DB::table("budgetproject")
          ->where("id_proyek",$project)
          ->where("id_kelompok",$kelompok)
          ->where("id_daftar",$daftar)
          ->pluck('limit','id');
        }

        return json_encode($states);
      }

      public function tmp($id_proyek, $id_kelompok, $id_daftar, $list, $kd, $ks, $unik){
        $kl  = $ks - $kd;
        $tsd = new Tmp;
        $tsd->id_proyek = $id_proyek;
        $tsd->id_kelompok = $id_kelompok;
        $tsd->id_daftar = $id_daftar;
        $tsd->kd_list = $list;
        $tsd->limit = $kl;
        $tsd->nominal_awal = $ks;
        $tsd->kd_unik = $unik;
        $tsd->save();

        return response()->json(['success' => 'Data is successfully updated']);
      }

      public function deletetmp($id_proyek, $id_kelompok, $id_daftar, $list, $unik){
        $terakhir = Tmp::where('kd_unik', $unik)->orderBy('id', 'DESC')->first();
        if ($terakhir) {
          $terakhir->delete();
        }

        return response()->json(['success' => 'Data is successfully updated']);
      }

      /**
       * Pindahkan pengajuan satu tahap. Jabatan dicek di server (tombol di layar bukan pengaman),
       * dan status hanya berubah kalau masih di tahap $from, sehingga klik ganda / lompat tahap ditolak.
       */
      private function approveStep(Request $request, array $roles, $from, array $data, ?callable $afterMove = null)
      {
        abort_unless(JabatanClassifier::hasRole(Auth::user()->jabatan, $roles), 403, 'Anda tidak berhak memproses tahap ini.');

        return DB::transaction(function () use ($request, $from, $data, $afterMove) {
          $moved = Pengajuan::whereKey($request->id_pengajuan)->where('status', (string) $from)->update($data);
          if (!$moved) {
            $this->fail('Pengajuan ini sudah diproses atau belum sampai di tahap Anda. Silakan muat ulang halaman.');
          }
          if ($afterMove) {
            $afterMove();
          }

          return Pengajuan::find($request->id_pengajuan);
        });
      }

      private function fail($message)
      {
        throw new HttpResponseException(response()->json(['errors' => [$message]], 422));
      }

      /** "1.500.000" atau "1.500.000,00" -> 1500000 */
      private function parseRupiah($value): int
      {
        return (int) preg_replace('/\D/', '', explode(',', (string) $value)[0]);
      }

      private function addNotif($text)
      {
        DB::insert('insert into notif (data, created_at, created_by) values (?, ?, ?)', [$text, date('Y-m-d H:i:s'), Auth::user()->name]);
      }

      private function notify($users, $dt, $subject, $text, $channel)
      {
        foreach ($users as $user) {
          if (!$user) {
            continue;
          }
          FonnteMessenger::send($user->phoneNumber, "Hai *".$user->name."*,\n\n".$subject." dengan *".$dt->no_pengajuan."* sebesar *Rp ".number_format($dt->nominal_pengajuan,0,',','.')."* ".$text."\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : ".url('/pengajuan'), ['channel' => $channel]);
        }
      }

      public function update(request $request){
        $lines = [];
        foreach ((array) $request->id_list as $i => $idList) {
          $lines[(int) $idList] = $this->parseRupiah($request->nominal_pengajuan[$i] ?? 0);
        }
        // Total dihitung dari rincian, bukan dari angka yang dikirim browser.
        $total = $lines ? array_sum($lines) : $this->parseRupiah($request->total_pengajuan);
        if ($total <= 0) {
          $this->fail('Nominal pengajuan harus lebih dari 0.');
        }

        $dt = $this->approveStep($request, ['Direktur Operasional'], 0, [
          'nominal_pengajuan' => $total,
          'status' => 1,
          'menyetujui_op' => Auth::user()->name,
        ], function () use ($request, $lines, $total) {
          foreach ($lines as $idList => $nominal) {
            Listpengajuan::whereId($idList)->where('id_pengajuan', $request->id_pengajuan)->update(['nominal_pengajuan' => $nominal]);
          }
          $this->addNotif('Nominal Pengajuan Telah Di Perbaharui dan Disetujui Head Department Senilai '.$total);
        });

        ActivityLogger::log('pengajuan', 'update', 'Pengajuan diperbaharui dan disetujui Head Department', $dt->no_pengajuan, 'pengajuan', $dt->id, ['status' => 1]);
        $this->notify([\App\User::find($dt->id_user)], $dt, 'Pengajuan Anda', "telah diterima Head Department.\n\nSaat ini sedang menunggu Proses Verifikasi oleh Finance.", 'pengajuan_approve_headdept_submitter');
        $this->notify(\App\User::where('jabatan','Finance')->get(), $dt, 'Pengajuan', "telah diterima.\n\nSaat ini sedang menunggu Proses Verifikasi Anda.", 'pengajuan_approve_headdept_finance');

        return response()->json(['success' => 'Data is successfully updated']);
      }

      public function approvefinace(request $request){
        $financeSupervisor = \App\User::where('jabatan','Finance Supervisor')->get();
        if($financeSupervisor->isEmpty()){
          return response()->json(['errors' => ['Belum ada user dengan role Finance Supervisor. Approval tidak dapat dilanjutkan.']], 422);
        }

        $dt = $this->approveStep($request, ['Finance'], 1, ['status' => 2, 'menyetujui' => Auth::user()->name]);
        $this->addNotif('Pengajuan Telah Disetujui Oleh Finance dengan ID '.$dt->no_pengajuan);

        ActivityLogger::log('pengajuan', 'approve', 'Pengajuan disetujui Finance', $dt->no_pengajuan, 'pengajuan', $dt->id, ['status' => 2]);
        $this->notify([\App\User::find($dt->id_user)], $dt, 'Pengajuan Anda', "telah diterima oleh HR GA.\n\nSaat ini sedang menunggu Proses Verifikasi Finance Supervisor.", 'pengajuan_approve_finance_submitter');
        $this->notify($financeSupervisor, $dt, 'Pengajuan', "telah diterima oleh HR GA.\n\nSaat ini sedang menunggu Proses Verifikasi Anda.", 'pengajuan_approve_finance_supervisor');

        return response()->json(['success' => 'Data is successfully updated']);
      }

      public function approvefinancesupervisor(request $request){
        $financeManager = \App\User::where('jabatan','Owner')->get();
        if($financeManager->isEmpty()){
          return response()->json(['errors' => ['Belum ada user dengan role Finance Manager (Owner). Approval tidak dapat dilanjutkan.']], 422);
        }

        $dt = $this->approveStep($request, ['Finance Supervisor'], 2, ['status' => 3]);
        $this->addNotif('Pengajuan Telah Disetujui Oleh Finance Supervisor dengan ID '.$dt->no_pengajuan);

        ActivityLogger::log('pengajuan', 'approve', 'Pengajuan disetujui Finance Supervisor', $dt->no_pengajuan, 'pengajuan', $dt->id, ['status' => 3]);
        $this->notify([\App\User::find($dt->id_user)], $dt, 'Pengajuan Anda', "telah diterima oleh Finance Supervisor.\n\nSaat ini sedang menunggu Proses Verifikasi Finance Manager.", 'pengajuan_approve_financesupervisor_submitter');
        $this->notify($financeManager, $dt, 'Pengajuan', "telah diterima oleh Finance Supervisor.\n\nSaat ini sedang menunggu Proses Verifikasi Anda.", 'pengajuan_approve_financesupervisor_manager');

        return response()->json(['success' => 'Data is successfully updated']);
      }

      public function approveowner(request $request){
        $nama = Auth::user()->name;

        $termin = [];
        foreach ((array) $request->nominal_termin as $i => $persen) {
          // Kosong berarti dibayar penuh (placeholder di form: 100).
          $termin[] = ['nominal' => $persen === null || $persen === '' ? 100 : (float) $persen, 'date' => $request->date[$i] ?? null];
        }
        $persen = array_column($termin, 'nominal');
        if (!$termin || min($persen) <= 0 || array_sum($persen) > 100) {
          $this->fail('Persentase termin harus lebih dari 0 dan totalnya tidak boleh melebihi 100%.');
        }

        $dt = $this->approveStep($request, ['Owner'], 3, ['status' => 4, 'mengetahui' => $nama], function () use ($request, $termin, $nama) {
          foreach ($termin as $row) {
            $tsd = new Pencairan;
            $tsd->id_pengajuan = $request->id_pengajuan;
            $tsd->nominal = $row['nominal'];
            $tsd->date = $row['date'];
            $tsd->status = 0;
            $tsd->created_by = $nama;
            $tsd->save();
          }
        });
        $this->addNotif('Pengajuan Telah Disetujui Oleh Owner dengan ID '.$dt->no_pengajuan);

        ActivityLogger::log('pengajuan', 'approve', 'Pengajuan disetujui Owner', $dt->no_pengajuan, 'pengajuan', $dt->id, ['status' => 4]);
        $this->notify([\App\User::find($dt->id_user)], $dt, 'Pengajuan Anda', "telah diterima oleh Finance.\n\nSaat ini sedang menunggu Proses Pencairan Finance.", 'pengajuan_approve_owner_submitter');
        $this->notify(\App\User::where('jabatan','Finance')->get(), $dt, 'Pengajuan', "telah diterima Direktur Utama.\n\nSilahkan lanjutkan proses pencairan.", 'pengajuan_approve_owner_finance');

        return response()->json(['success' => 'Data is successfully updated']);
      }

      /**
       * Nomor dibuat server dengan project terkunci. Dulu dihitung di browser saat project dipilih,
       * jadi dua orang yang membuka form bersamaan mendapat nomor yang sama.
       */
      private function nextNoPengajuan($idProject): string
      {
        $project = DB::table('master_project')->where('id', $idProject)->lockForUpdate()->first();
        if (!$project) {
          $this->fail('Project tidak ditemukan.');
        }

        $urut = DB::table('pengajuan')->where('id_project', $idProject)->count();
        do {
          $nomor = 'UUDP.'.$project->no_project.'.000'.$urut++;
        } while (DB::table('pengajuan')->where('no_pengajuan', $nomor)->exists());

        return $nomor;
      }

      public function store(request $request){
        $nama = Auth::user()->name;

        $lines = [];
        foreach ((array) $request->id_kelompok as $i => $idKelompok) {
          $lines[] = [
            'id_kelompok' => $idKelompok,
            'id_daftar' => $request->id_daftar[$i] ?? null,
            'limit' => $this->parseRupiah($request->id_budget[$i] ?? 0),
            'keterangan' => $request->keterangan_pengajuan[$i] ?? null,
            'nominal_pengajuan' => $this->parseRupiah($request->nominal_pengajuan[$i] ?? 0),
          ];
        }
        $total = array_sum(array_column($lines, 'nominal_pengajuan'));
        if ($total <= 0) {
          $this->fail('Rincian pengajuan wajib diisi dan nominalnya harus lebih dari 0.');
        }

        $pengajuan = DB::transaction(function () use ($request, $lines, $total, $nama) {
          $kitabs = new Pengajuan;
          $kitabs->no_pengajuan = $this->nextNoPengajuan($request->id_project);
          $kitabs->id_project = $request->id_project;
          $kitabs->id_user = Auth::id();
          $kitabs->nominal_pengajuan = $total;
          $kitabs->status = 0;
          $kitabs->created_by = $nama;
          $kitabs->save();

          foreach ($lines as $line) {
            $tsd = new Listpengajuan;
            $tsd->id_pengajuan = $kitabs->id;
            foreach ($line as $kolom => $nilai) {
              $tsd->$kolom = $nilai;
            }
            $tsd->created_by = $nama;
            $tsd->save();
          }

          $this->addNotif('Telah Melakukan Pengajuan Dana Sebesar '.$total.' Dengan Nomor Pengajuan '.$kitabs->no_pengajuan);

          return $kitabs;
        });

        ActivityLogger::log('pengajuan', 'create', 'Pengajuan baru dibuat', $pengajuan->no_pengajuan, 'pengajuan', $pengajuan->id, ['status' => 0]);
        $this->notify([Auth::user()], $pengajuan, 'Pengajuan Anda', "telah diterima.\n\nSaat ini sedang menunggu Proses Verifikasi Head Department.", 'pengajuan_store_submitter');
        $this->notify(\App\User::where('jabatan','Direktur Operasional')->get(), $pengajuan, 'Pengajuan', "telah diterima.\n\nSaat ini sedang menunggu Proses Verifikasi Anda.", 'pengajuan_store_dirops');

        return response()->json(['success' => 'Data Added successfully.']);
      }

}
