<?php

namespace App\Http\Controllers;
use DB;
use Illuminate\Http\Request;
use DataTables;
use App\Pengajuan;
use App\Pencairan;
use App\User;
use App\Listpengajuan;
use App\Master_project;
use App\Detail_pencairan;
use App\Notif_push;
use Auth;
use Validator;
use App\Services\Accurate\AccurateRequest;
use App\Support\EvidenceFileNaming;
use App\Support\FonnteMessenger;
use App\Support\JabatanClassifier;
use App\Support\MonthRange;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
// use \Yajra\Datatables\Datatables;

class PencairanController extends Controller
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
        $project = DB::table('master_project')->get();
        $kelompok = DB::table('master_kelompok_kegiatan')->get();
        $daftar = DB::table('master_daftar_rencana')->get();

          if(request()->ajax())
          {

            $jabatan = Auth::user()->jabatan;
            if(in_array($jabatan, ['superadmin', 'admin', 'Owner'], true)){
            $data = DB::table('pengajuan')
            ->join('master_project','pengajuan.id_project','master_project.id')
            ->select('pengajuan.*','master_project.nama','master_project.no_project','master_project.keterangan')
            ->orderBy('pengajuan.id','DESC')
            ->where('pengajuan.mengetahui', '!=', null)
            ->where('pengajuan.menyetujui', '!=', null);
            if(!empty($request->first) && !empty($request->last))
                         {
                             $first = $request->first;
                             $last = $request->last;
                             list($from, $to) = MonthRange::between($first, $last);

                          $data = $data->whereBetween('pengajuan.created_at',[$from,$to]);

                         }

            $data = $data->get();
           return datatables()->of($data)
           ->addColumn('action', function ($data) {
             if($data->sisa_pengajuan != null){
              $cek_notifpush = DB::table('notif_push')->where('id_pengajuan',$data->id)->where('jabatan','Owner')->where('read_at','')->count();
              if($cek_notifpush>0) {
              $showicon =  '<i class="fa fa-info-circle" style="color:red"></i>';
              } else {
              $showicon= '';
              }
             $button = '<button name="owner" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="owner btn btn-success  btn-sm">Rp '.number_format($data->nominal_pengajuan,0, ',' , '.').'&nbsp;'.$showicon.'</button>';

           }else {
              $cek_notifpush = DB::table('notif_push')->where('id_pengajuan',$data->id)->where('jabatan','Owner')->where('read_at','')->count();
              if($cek_notifpush>0) {
              $showicon =  '<i class="fa fa-info-circle" style="color:red"></i>';
              } else {
              $showicon= '';
              }
             $button = '<button name="owner" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="owner btn btn-secondary btn-sm">Rp '.number_format($data->nominal_pengajuan,0, ',' , '.').'&nbsp;'.$showicon.'</button>';
           }
             $button .= '&nbsp;&nbsp;';

             return $button;

           })
           ->addColumn('totalpengajuan', function ($data) {
             if($data->sisa_pengajuan != 0){
             $button = '<label style="font-size:15px;"> Rp '.number_format($data->nominal_pengajuan,0, ',' , '.').'</label><br><span style="font-size:10px;"> Sisa Pengajuan: Rp '.number_format($data->sisa_pengajuan,0, ',' , '.').'</span>';
           }else {
             $button = '<label> Rp. '.number_format($data->nominal_pengajuan,0, ',' , '.').'</label>';
           }
             $button .= '&nbsp;&nbsp;';

             return $button;

           })
           ->rawColumns(['action','totalpengajuan'])
           ->make(true);
        }elseif($jabatan == 'Finance'){
          $id_user = Auth::user()->id;
          $data = DB::table('pengajuan')
          ->join('master_project','pengajuan.id_project','master_project.id')
          ->select('pengajuan.*','master_project.nama','master_project.no_project','master_project.keterangan')
          ->orderBy('pengajuan.id','DESC')
          ->where('pengajuan.mengetahui', '!=', null)
          ->where('pengajuan.menyetujui', '!=', null);
          if(!empty($request->first) && !empty($request->last))
                       {
                           $first = $request->first;
                           $last = $request->last;
                           list($from, $to) = MonthRange::between($first, $last);

                        $data = $data->whereBetween('pengajuan.created_at',[$from,$to]);

                       }

                       return datatables()->of($data)
                       ->addColumn('action', function ($data) {
                         if($data->sisa_pengajuan != null){
                          $cek_notifpush = DB::table('notif_push')->where('id_pengajuan',$data->id)->where('jabatan','Finance')->where('read_at','')->count();
                         if($cek_notifpush>0) {
                            $showicon =  '<i class="fa fa-info-circle" style="color:red"></i>';
                          } else {
                            $showicon= '';
                          }
                         $button = '<button name="proses" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="proses btn btn-success  btn-sm">Rp  '.number_format($data->nominal_pengajuan,0, ',' , '.').'&nbsp;'.$showicon.'</button>';

                       }else {
                         $cek_notifpush = DB::table('notif_push')->where('id_pengajuan',$data->id)->where('jabatan','Finance')->where('read_at','')->count();
                         if($cek_notifpush>0) {
                            $showicon =  '<i class="fa fa-info-circle" style="color:red"></i>';
                          } else {
                            $showicon= '';
                          }
                         $button = '</i><button name="proses" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="proses btn btn-secondary btn-sm">
                           Rp '.number_format($data->nominal_pengajuan,0, ',' , '.').'&nbsp;'.$showicon.'</button>';
                       }
                         $button .= '&nbsp;&nbsp;';

                         return $button;

                       })
                       ->addColumn('totalpengajuan', function ($data) {
                         if($data->sisa_pengajuan != 0){
                         $button = '<label style="font-size:15px;"> Rp '.number_format($data->nominal_pengajuan,0, ',' , '.').'</label><br><span style="font-size:10px;"> Sisa Pengajuan: Rp '.number_format($data->sisa_pengajuan,0, ',' , '.').'</span>';
                       }else {
                         $button = '<label> Rp. '.number_format($data->nominal_pengajuan,0, ',' , '.').'</label>';
                       }
                         $button .= '&nbsp;&nbsp;';

                         return $button;

                       })
                       ->rawColumns(['action','totalpengajuan'])
                       ->make(true);
        }else {
          $id_user = Auth::user()->id;
          $data = DB::table('pengajuan')
          ->join('master_project','pengajuan.id_project','master_project.id')
          ->select('pengajuan.*','master_project.nama','master_project.no_project','master_project.keterangan')
          ->orderBy('pengajuan.id','DESC')
          ->where('pengajuan.mengetahui', '!=', null)
          ->where('pengajuan.id_user', $id_user)
          ->where('pengajuan.menyetujui', '!=', null);
          if(!empty($request->first) && !empty($request->last))
                       {
                           $first = $request->first;
                           $last = $request->last;
                           list($from, $to) = MonthRange::between($first, $last);

                        $data = $data->whereBetween('pengajuan.created_at',[$from,$to]);

                       }

                       return datatables()->of($data)
                       ->addColumn('action', function ($data) {
                         if($data->sisa_pengajuan != null){

                         $button = '<button name="proses" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="proses btn btn-success  btn-sm">Rp '.number_format($data->nominal_pengajuan,0, ',' , '.').'</button>';

                       }else {
                         $button = '<button name="proses" id="'.$data->id.'" data-toggle="modal" data-target=".bd-example-modal-xl" class="proses btn btn-secondary btn-sm">Rp '.number_format($data->nominal_pengajuan,0, ',' , '.').'</button>';
                       }
                         $button .= '&nbsp;&nbsp;';

                         return $button;

                       })
                       ->addColumn('totalpengajuan', function ($data) {
                         if($data->sisa_pengajuan != 0){
                         $button = '<label style="font-size:15px;"> Rp '.number_format($data->nominal_pengajuan,0, ',' , '.').'</label><br><span style="font-size:10px;"> Sisa Pengajuan: Rp '.number_format($data->sisa_pengajuan,0, ',' , '.').'</span>';
                       }else {
                         $button = '<label> Rp. '.number_format($data->nominal_pengajuan,0, ',' , '.').'</label>';
                       }
                         $button .= '&nbsp;&nbsp;';

                         return $button;

                       })
                       ->rawColumns(['action','totalpengajuan'])
                       ->make(true);
        }

      }
           return view('pencairan.index',['project' => $project, 'kelompok' => $kelompok, 'daftar' => $daftar ]);
      }

      public function totalpencairan(Request $request){
        $data = DB::table('pengajuan')
        ->select( DB::raw('SUM(nominal_pengajuan - sisa_pengajuan) as total'))
        ->whereNotNull('sisa_pengajuan')
        ->where('status',4);
        if(!empty($request->first) && !empty($request->last))
                     {
                         $first = $request->first;
                         $last = $request->last;
                         list($from, $to) = MonthRange::between($first, $last);

                      $data = $data->whereBetween('created_at',[$from,$to]);

                     }
              $data = $data->get();

          $array = array();
          foreach ($data as $key) {
            $array[] = number_format( $key->total,0, ',' , '.');

          }

              return json_encode($array);

      }

      public function cektermin($id){
        $this->abortUnlessViewable($id);
        $data = DB::table("pencairan")
        ->where("id_pengajuan",$id)
        ->orderBy('id','ASC')
        ->get();
        $cou = DB::table("pencairan")
        ->where("id_pengajuan",$id)
        ->orderBy('id','ASC')
        ->count();
        $sum =  DB::table('pencairan')
        ->where("id_pengajuan",$id)
        ->where("status", 1)
        ->sum('nominal');
        return response()->json(['hasil' => $data, 'cek' => $cou, 'sum' => $sum]);
      }

      public function sisapencairan(Request $request){
        $data = DB::table('pengajuan')
        ->select( DB::raw('SUM(sisa_pengajuan) as total'))
        ->whereNotNull('sisa_pengajuan')
        ->where('status',4);
        if(!empty($request->first) && !empty($request->last))
                     {
                         $first = $request->first;
                         $last = $request->last;
                         list($from, $to) = MonthRange::between($first, $last);

                      $data = $data->whereBetween('created_at',[$from,$to]);

                     }
              $data = $data->get();

          $array = array();
          foreach ($data as $key) {
            $array[] = number_format( $key->total,0, ',' , '.');

          }

              return json_encode($array);

      }


      public function insertPencairan($id) {
         $data = Pengajuan::where('no_pengajuan', $id)->first();
         if (!$data && is_numeric($id)) {
             $data = Pengajuan::find((int) $id);
         }
         if (!$data) {
             abort(404, 'Pengajuan tidak ditemukan. Buka halaman ini dari nomor inquiry di daftar Settlement, atau pastikan nomor inquiry / ID pengajuan benar.');
         }

         $id_pengajuan = (int) $data->id;
         $this->abortUnlessViewable($id_pengajuan);
         $pengajuan = DB::select('SELECT * FROM pengajuan WHERE id = ?', [$id_pengajuan]);
         if (empty($pengajuan)) {
             abort(404, 'Pengajuan tidak ditemukan.');
         }

         $departemen = DB::select("SELECT * FROM departemen ORDER BY id DESC");
         $karyawan = $data->id_user
             ? User::where('id', $data->id_user)->first()
             : null;

         $pencairan = DB::select(
             "SELECT pencairan.*, "
             . "(SELECT COUNT(*) FROM notif_push WHERE notif_push.id_pencairan = pencairan.id AND jabatan='Finance' AND read_at='') AS jumlah_notif, "
             . "(SELECT COUNT(*) FROM notif_push WHERE notif_push.id_pencairan = pencairan.id AND jabatan='Owner' AND read_at='') AS jumlah_notif_owner "
             . "FROM pencairan WHERE pencairan.id_pengajuan = ?",
             [$id_pengajuan]
         );
         $kasbank = DB::select("SELECT * FROM kasbank");
         return view('pencairan.addPencairan', ['pengajuan' => $pengajuan, 'karyawan' => $karyawan, 'pencairan' => $pencairan, 'kasbank' => $kasbank, 'departemen' => $departemen]);
      }

      public function edit($id) {
        if(request()->ajax())
        {
            $data = Pencairan::findOrFail($id);
            $id_pengajuan = $data['id_pengajuan'];
            $this->abortUnlessViewable($id_pengajuan);
            $qry_pengajuan = DB::table("pengajuan")->where("id",$id_pengajuan)->pluck("id_user");
            $qry_project = DB::table("pengajuan")->where("id",$id_pengajuan)->pluck("id_project");
            $id_user = $qry_pengajuan['0'];
            $id_project = $qry_project['0'];
            $user = User::findOrFail($id_user);
            $project = Master_project::findOrFail($id_project);
            $qry_nominal = DB::table("pengajuan")->where("id",$id_pengajuan)->pluck("nominal_pengajuan");
            $pres = $data['nominal'];
            $nilai_trf = number_format( ($pres/100) * $qry_nominal['0'],0, ',' , '.');
            return response()->json(['data' => $data,'user'=>$user,'project'=>$project,'nilai_trf'=>$nilai_trf]);
        }
      }


      public function detailPush($id) {

        $id_pengajuan = Pencairan::findOrFail($id)->id_pengajuan;
        $this->abortUnlessViewable($id_pengajuan);
        $qry_notifpush = DB::table("notif_push")->where("id_pengajuan",$id_pengajuan)->where('id_pencairan',$id)->where('read_at','')->pluck("id");
        abort_if($qry_notifpush->isEmpty(), 404);
        $id_notif = $qry_notifpush['0'];

        DB::table('notif_push')->where('id_pengajuan', $id_pengajuan)->where('id_pencairan',$id)->update(['read_at' => date('d-m-Y')]);

        if(request()->ajax())
        {
            $data = Notif_push::findOrFail($id_notif);
            return response()->json(['data' => $data]);
        }
      }

      public function getMetode($id) {
          $daftar = DB::table("listkasbank")->where("kode_list",$id)->pluck("nama_list","kode_kasbank");
          return json_encode($daftar);
      }

      private function fail($message)
      {
        throw new HttpResponseException(response()->json(['errors' => [$message]], 422));
      }

      private function authorizeRole(array $roles)
      {
        abort_unless(JabatanClassifier::hasRole(Auth::user()->jabatan, $roles), 403, 'Anda tidak berhak melakukan aksi ini.');
      }

      /** Karyawan hanya boleh melihat pencairan dari pengajuannya sendiri. */
      private function abortUnlessViewable($id_pengajuan)
      {
        abort_if(
            JabatanClassifier::isEmployeeLike(Auth::user()->jabatan)
            && !Pengajuan::whereKey($id_pengajuan)->where('id_user', Auth::id())->exists(),
            403
        );
      }

      public function storePayment(Request $request)
      {
        $this->authorizeRole(['Finance']);

        $error = Validator::make($request->all(), [
            'id'    =>  'required',
            'metode'    =>  'required',
            'sumber'    =>  'required',
            'penerima'    =>  'required',
            'bank'    =>  'required',
            'no_rek'    =>  'required',
            'transDate'    =>  'required|date_format:d/m/Y',
            'file_bukti'         =>  'required|file|mimes:jpg,jpeg,png,gif,webp,pdf',
        ]);

        if($error->fails())
        {
            return response()->json(['errors' => $error->errors()->all()]);
        }

        // Nama & ekstensi file ditentukan server dari isi file, bukan dari nama file kiriman browser.
        $image = $request->file('file_bukti');
        $new_name = EvidenceFileNaming::generateFilename((string) $image->getMimeType(), (string) $image->getClientOriginalExtension());
        $image->move(public_path('images/file_bukti'), $new_name);

        try {
            $dt = DB::transaction(function () use ($request, $new_name) {
                return $this->recordPayment($request, $new_name);
            });
        } catch (\Throwable $e) {
            @unlink(public_path('images/file_bukti/'.$new_name));
            if ($e instanceof HttpResponseException) {
                throw $e;
            }
            Log::error('Pencairan gagal disimpan', ['id_pencairan' => $request->id, 'error' => $e->getMessage()]);

            return response()->json(['errors' => ['Pencairan gagal disimpan. '.$e->getMessage()]]);
        }

        $user = User::find($dt->id_user);
        if ($user) {
            FonnteMessenger::send($user->phoneNumber, "Hai *".$user->name."*,\n\nPengajuan Anda dengan *".$dt->no_pengajuan."* sebesar *Rp ".number_format($dt->nominal_pengajuan,0,',','.')."* telah dicairkan.\n\nTerima kasih.\n\nKlik untuk melihat detail pengajuan : ".url('/pengajuan'), ['channel' => 'pencairan_submitter']);
        }

        return response()->json(['success' => 'Data Added successfully.']);
      }

      /** Dijalankan di dalam transaksi: kalau Accurate menolak, catatan lokal ikut dibatalkan. */
      private function recordPayment(Request $request, $file_bukti)
      {
        $pencairan = Pencairan::whereKey($request->id)->lockForUpdate()->first();
        if (!$pencairan) {
            $this->fail('Termin pencairan tidak ditemukan.');
        }
        if ((string) $pencairan->status === '1') {
            $this->fail('Termin ini sudah dicairkan.');
        }
        $pengajuan = Pengajuan::whereKey($pencairan->id_pengajuan)->lockForUpdate()->first();
        if (!$pengajuan || (int) $pengajuan->status !== 4) {
            $this->fail('Pengajuan belum disetujui sampai tahap akhir.');
        }

        // Nominal dari persentase termin yang disetujui, bukan dari form.
        $persen = $pencairan->nominal === null || $pencairan->nominal === '' ? 100 : (float) $pencairan->nominal;
        $nominal = round($persen / 100 * (float) $pengajuan->nominal_pengajuan);

        Detail_pencairan::create([
            'id_pencairan'        =>  $pencairan->id,
            'metode'        =>  $request->metode,
            'sumber'        =>  $request->sumber,
            'tgl_pencairan'        =>  Carbon::createFromFormat('d/m/Y', $request->transDate)->format('Y-m-d'),
            'penerima'        =>  $request->penerima,
            'bank'        =>  $request->bank,
            'no_rek'        =>  $request->no_rek,
            'nominal'        =>  $nominal,
            'keterangan'        =>  $request->description,
            'created_by'        =>  Auth::user()->username,
            'updated_by'        =>  "-",
            'file_bukti'             =>  $file_bukti
        ]);

        $pencairan->update(['status' => 1, 'nominal' => $persen]);
        DB::table('notif_push')->where('id_pengajuan', $pengajuan->id)->where('id_pencairan', $pencairan->id)->update(['read_at' => date('d-m-Y')]);
        DB::insert('insert into notif (data, created_at, created_by) values (?, ?, ?)', ['Pengajuan Anda Telah Dicairkan Dengan ID '.$pengajuan->no_pengajuan.' Dengan Nominal '.number_format($nominal,0,',','.'), date('Y-m-d H:i:s'), Auth::user()->name]);

        $dibayar = (float) Pencairan::where('id_pengajuan', $pengajuan->id)->where('status', 1)->sum('nominal');
        $pengajuan->update(['sisa_pengajuan' => round((float) $pengajuan->nominal_pengajuan * (1 - $dibayar / 100))]);

        // Terakhir: posting jurnal umum. Exception di sini membatalkan semua perubahan di atas.
        $baris = [
            'amount' => $nominal,
            'subsidiaryType' => 'EMPLOYEE',
            'employeeNo' => User::whereKey($pengajuan->id_user)->value('username'),
            'departmentName' => $request->departmentName,
            'projectNo' => Master_project::whereKey($pengajuan->id_project)->value('no_project'),
        ];
        AccurateRequest::send('POST', '/accurate/api/journal-voucher/save.do', [
            'detailJournalVoucher' => [
                ['accountNo' => '12005', 'amountType' => 'DEBIT'] + $baris,
                ['accountNo' => $request->sumber, 'amountType' => 'CREDIT'] + $baris,
            ],
            'transDate' => $request->transDate,
            'description' => $request->description,
        ]);

        return $pengajuan;
      }

      public function storePushNotif(Request $request)
      {
          $this->abortUnlessViewable($request->id_pengajuan);
          $rules = array(
              'id_pengajuan'    =>  'required',
              'id_pencairan'    =>  'required',
          );

          $error = Validator::make($request->all(), $rules);

          if($error->fails())
          {
              return response()->json(['errors' => $error->errors()->all()]);
          }

          $form_data = array(
              'id_pencairan'        =>  $request->id_pencairan,
              'id_pengajuan'        =>  $request->id_pengajuan,
              'id_user'        =>  Auth::id(),
              'jabatan'        =>  "Finance",
              'keterangan'        =>  "Melakukan permintaan pencairan dana berdasarkan termin sebesar ".$request->nominal."%",
              'created_by'        =>  Auth::user()->username,
              'updated_by'        =>  "-",
          );

          Notif_push::create($form_data);
          return response()->json(['success' => 'Data Added successfully.']);
      }

      public function storePushNotifOwner(Request $request)
      {
          $this->authorizeRole(['Finance']);
          $rules = array(
              'id_pengajuan'    =>  'required',
              'id_pencairan'    =>  'required',
          );

          $error = Validator::make($request->all(), $rules);

          if($error->fails())
          {
              return response()->json(['errors' => $error->errors()->all()]);
          }

          $form_data = array(
              'id_pencairan'        =>  $request->id_pencairan,
              'id_pengajuan'        =>  $request->id_pengajuan,
              'id_user'        =>  Auth::id(),
              'jabatan'        =>  "Owner",
              'keterangan'        =>  $request->keterangan,
              'created_by'        =>  Auth::user()->username,
              'updated_by'        =>  "-",
          );

          Notif_push::create($form_data);
          return response()->json(['success' => 'Data Added successfully.']);
      }

      public function getDetailPencairan(request $request) {
        $id = $request->id;
        $pencairan = DB::select('SELECT * FROM detail_pencairan WHERE id_pencairan = ?', [$id]);
        if (empty($pencairan)) {
            return response(
                '<div class="modal-body"><div class="alert alert-warning">Detail settlement belum ada di sistem.</div><hr><center><button type="button" class="btn btn-primary" data-dismiss="modal">Tutup</button></center></div>',
                200
            );
        }
        $qry_metode = $pencairan[0]->metode;
        $qry_sumber = $pencairan[0]->sumber;
        $username = $pencairan[0]->created_by;
        $sumber = DB::table('listkasbank')->where('kode_kasbank', $qry_sumber)->value('nama_list');
        $metode = DB::table('kasbank')->where('kode_perkiraan', $qry_metode)->value('nama');
        if ($sumber === null) {
            $sumber = '(sumber tidak ditemukan di master)';
        }
        if ($metode === null) {
            $metode = '(metode tidak ditemukan di master)';
        }
        $query = DB::table('pencairan')->where('id', $id)->pluck('id_pengajuan');
        if ($query->isEmpty()) {
            return response(
                '<div class="modal-body"><div class="alert alert-warning">Data pencairan tidak ditemukan.</div><hr><center><button type="button" class="btn btn-primary" data-dismiss="modal">Tutup</button></center></div>',
                200
            );
        }
        $id_pengajuan = $query[0];
        $this->abortUnlessViewable($id_pengajuan);
        $query_proyek = DB::table('pengajuan')->where('id', $id_pengajuan)->pluck('id_project');
        $id_proyek = $query_proyek->isNotEmpty() ? $query_proyek[0] : null;
        $pengajuan = DB::select('SELECT * FROM pengajuan WHERE id = ?', [$id_pengajuan]);
        if (empty($pengajuan)) {
            return response(
                '<div class="modal-body"><div class="alert alert-warning">Pengajuan tidak ditemukan.</div><hr><center><button type="button" class="btn btn-primary" data-dismiss="modal">Tutup</button></center></div>',
                200
            );
        }
        $proyek = [];
        if ($id_proyek !== null && $id_proyek !== '') {
            $proyek = DB::select('SELECT * FROM master_project WHERE id = ?', [$id_proyek]);
        }
        $user = DB::select('SELECT name FROM users WHERE username = ?', [$username]);
        $pengirim = !empty($user) ? $user[0]->name : ($username ?: '-');
        return view('pencairan/detail_pencairan', ['id' => $id, 'pencairan' => $pencairan, 'pengajuan' => $pengajuan, 'proyek' => $proyek, 'metode' => $metode, 'sumber' => $sumber, 'pengirim' => $pengirim]);
      }

      /** Termin hanya boleh diatur Owner, dan hanya selama belum dicairkan. */
      private function unpaidTerminOrFail($id)
      {
        $termin = Pencairan::find($id);
        if (!$termin) {
          $this->fail('Termin pencairan tidak ditemukan.');
        }
        if ((string) $termin->status === '1') {
          $this->fail('Termin yang sudah dicairkan tidak bisa diubah atau dihapus.');
        }

        return $termin;
      }

      public function addtermin($id){
        $this->authorizeRole(['Owner']);
        abort_unless(Pengajuan::whereKey($id)->where('status', '4')->exists(), 404);

        $tsd = new Pencairan;
        $tsd->id_pengajuan = $id;
        $tsd->nominal = 0;
        $tsd->status = 0;
        $tsd->save();

        return response()->json($tsd->id);
      }

      public function updatedtermin(request $request){
        $this->authorizeRole(['Owner']);

        DB::transaction(function () use ($request) {
          $pengajuanIds = [];
          foreach ((array) $request->id_termins as $i => $id) {
            $termin = Pencairan::find($id);
            // Termin yang sudah dicairkan ikut terkirim dari form (readonly); biarkan apa adanya.
            if (!$termin || (string) $termin->status === '1') {
              continue;
            }
            $persen = (float) ($request->nominal_termin[$i] ?? 0);
            if ($persen <= 0) {
              $this->fail('Persentase termin harus lebih dari 0.');
            }
            $termin->update([
                'nominal'     =>  $persen,
                'date'        =>  $request->date[$i] ?? null,
                'created_by'  =>  Auth::user()->name
            ]);
            $pengajuanIds[$termin->id_pengajuan] = true;
          }

          foreach (array_keys($pengajuanIds) as $idPengajuan) {
            if ((float) Pencairan::where('id_pengajuan', $idPengajuan)->sum('nominal') > 100) {
              $this->fail('Total persentase termin tidak boleh melebihi 100%.');
            }
          }
        });

        return response()->json(['success' => 'Data is successfully updated']);
      }

      public function push(request $request){
        return response()->json(['success' => 'Data is successfully updated']);
      }

      public function delete($id){
        $this->authorizeRole(['Owner']);
        $this->unpaidTerminOrFail($id)->delete();

        return response()->json(['success' => 'Data is successfully updated']);
      }

}
