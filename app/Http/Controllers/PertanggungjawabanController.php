<?php

namespace App\Http\Controllers;
use DB;
use Illuminate\Http\Request;
use DataTables;
use App\Pengajuan;
use App\Pertanggungjawaban;
use App\Detail_pertanggungjawaban;
use App\Finish_pertanggungjawaban;
use App\Listpengajuan;
use App\User;
use App\Master_project;
use App\Support\JabatanClassifier;
use Auth;
use Validator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
// use \Yajra\Datatables\Datatables;

class PertanggungjawabanController extends Controller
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
            $data = Pengajuan::join('master_project','pengajuan.id_project','master_project.id')
            ->select('pengajuan.*','master_project.nama','master_project.no_project','master_project.keterangan')
            ->where('pengajuan.sisa_pengajuan', 0);

            if(JabatanClassifier::isEmployeeLike(auth()->user()->jabatan))
                $data = $data->where('pengajuan.id_user', auth()->id());

            if(auth()->user()->jabatan == "Direktur Operasional")
                $data = $data->where('pj_status',0);

            if(auth()->user()->jabatan == "Finance")
            $data = $data->where('pj_status',1);

            if(auth()->user()->jabatan == "Owner")
            $data = $data->where('pj_status',2);

        
            $data = $data->get();
            return datatables()->of($data)
            ->addColumn('action', function ($data) {
                $button = '<a href="insertPertanggungjawaban/' . $data->no_pengajuan . '" id="'.$data->id.'" class="report btn btn-success btn-sm">SELESAI</button>';

                if($data->pj_status == 0) {
                    $button = '<a href="insertPertanggungjawaban/' . $data->no_pengajuan . '" id="'.$data->id.'" class="report btn btn-secondary btn-sm">LAPORKAN</button>';
                }
                
                if($data->pj_status == 1) {
                    $button = '<a href="insertPertanggungjawaban/' . $data->no_pengajuan . '" id="'.$data->id.'" class="report btn btn-success btn-sm">APPROVED<br>Dir Ops</button>';
                }
                
                if($data->pj_status == 2) {
                    $button = '<a href="insertPertanggungjawaban/' . $data->no_pengajuan . '" id="'.$data->id.'" class="report btn btn-success btn-sm">APPROVED<br>Finance</button>';
                }
                
                if($data->pj_status == 3) {
                    $button = '<a href="insertPertanggungjawaban/' . $data->no_pengajuan . '" id="'.$data->id.'" class="report btn btn-success btn-sm">SELESAI</button>';
                }

                // if($data->sisa_pelaporan != 0){
                // }else {
                //     $button = '<a href="insertPertanggungjawaban/' . $data->no_pengajuan . '" id="'.$data->id.'" class="report btn btn-success btn-sm">SELESAI</button>';
                // }
                $button .= '&nbsp;&nbsp;';
            return $button;

            })->addColumn('nominal_pengajuan', function ($data) {
                return number_format($data->nominal_pengajuan,0,'.',',');
                
            })->addColumn('pertanggungjawaban', function ($data) {
                $button = '<label style="font-size:15px;"> Rp '.number_format($data->selisih[0]->nominal,0,',','.').'</label><br><span style="font-size:10px;"> Selisih: Rp '.number_format($data->nominal_pengajuan - $data->selisih[0]->nominal,0,',','.').'</span>';
                $button .= '&nbsp;&nbsp;';
                // return $data->selisih[0]->nominal;
                return $button;
            })->rawColumns(['action','pertanggungjawaban'])->make(true);
        }
        return view('pertanggungjawaban.index',['project' => $project, 'kelompok' => $kelompok, 'daftar' => $daftar ]);
    }

    public function insertPertanggungjawaban($id) {
      	$pengajuan = DB::select( "SELECT * FROM pengajuan WHERE no_pengajuan=?", [$id]);
        abort_if(empty($pengajuan), 404);
        $id_pengajuan = $pengajuan['0']->id;
        $this->accessiblePengajuanOrAbort($id_pengajuan);
        $id_user = $pengajuan['0']->id_user;
        $id_project = $pengajuan['0']->id_project;
        $user = User::findOrFail($id_user);
        $project = Master_project::findOrFail($id_project);
        $username = $user->username;
        $no_project = $project->no_project;
        $list_pengajuan = DB::select( "SELECT *,list_pengajuan.id AS id_main, master_kelompok_kegiatan.nama AS nama_kelompok, master_daftar_rencana.nama AS nama_daftar FROM list_pengajuan LEFT JOIN master_kelompok_kegiatan ON list_pengajuan.id_kelompok=master_kelompok_kegiatan.id_kelompok LEFT JOIN master_daftar_rencana ON list_pengajuan.id_daftar=master_daftar_rencana.id_daftar WHERE id_pengajuan='$id_pengajuan' ORDER BY list_pengajuan.id ASC");
        $kasbank = DB::select( "SELECT * FROM kasbank");
        $departemen = DB::select( "SELECT * FROM departemen ORDER BY id DESC");
        $count_status = DB::table('list_pengajuan')->where('id_pengajuan',$id_pengajuan)->where('status_pertanggungjawaban','!=','1')->count();
        $dana_dilaporkan = DB::table('detail_pertanggungjawaban')->where('id_pengajuan',$id_pengajuan)->where('status_tambahan',0)->selectRaw('sum(nominal_realisasi) as dana')->get();
        $cek_view = DB::table('finish_pertanggungjawaban')->where('id_pengajuan',$id_pengajuan)->count();
        if ($cek_view==0) {
            return view('pertanggungjawaban.addPertanggungjawaban',['pengajuan'=>$pengajuan,'list_pengajuan'=>$list_pengajuan,'departemen'=>$departemen,'kasbank'=>$kasbank,'count_status'=>$count_status,'dana_dilaporkan'=>$dana_dilaporkan,'id_pengajuan'=>$id_pengajuan,'username'=>$username,'no_project'=>$no_project]);
        } else {
            $pengajuandt = Pengajuan::where('no_pengajuan', $id)->first();
            $pj = DB::select( "SELECT *,nominal_realisasi,images,departemen.nama_departemen,deskripsi FROM list_pengajuan LEFT JOIN detail_pertanggungjawaban ON list_pengajuan.id = detail_pertanggungjawaban.id_listpengajuan LEFT JOIN pertanggungjawaban ON list_pengajuan.id=pertanggungjawaban.id_listpengajuan  LEFT JOIN departemen ON detail_pertanggungjawaban.id_departemen=departemen.id_dep WHERE detail_pertanggungjawaban.id_pengajuan='$id_pengajuan' ORDER BY list_pengajuan.id ASC");
            $finish = DB::select( "SELECT * FROM finish_pertanggungjawaban LEFT JOIN kasbank ON finish_pertanggungjawaban.metode=kasbank.kode_perkiraan LEFT JOIN listkasbank ON finish_pertanggungjawaban.sumber=listkasbank.kode_kasbank WHERE id_pengajuan='$id_pengajuan'");
            return view('pertanggungjawaban.finishPertanggungjawaban',[
                'pengajuan'=>$pengajuan,
                'list_pengajuan'=>$list_pengajuan,
                'departemen'=>$departemen,
                'data' => $pengajuandt,
                'kasbank'=>$kasbank,
                'count_status'=>$count_status,
                'dana_dilaporkan'=>$dana_dilaporkan,
                'id_pengajuan'=>$id_pengajuan,
                'pj'=>$pj,
                'deskripsi_pj'=>$pj,
                'finish'=>$finish]);
        }

    }

    public function getPertanggungjawaban(Request $request){
        $id_listpengajuan = $request->id;
        $this->accessiblePengajuanOrAbort($this->listPengajuanOrAbort($id_listpengajuan)->id_pengajuan);
        $pengajuan = DB::select( "SELECT * FROM list_pengajuan WHERE id=?", [$id_listpengajuan]);
        $id_subinduk = $pengajuan['0']->id_daftar;
        $daftar_rencana = DB::select( "SELECT * FROM master_daftar_rencana WHERE id_daftar='$id_subinduk'");
        $noWithIndent = $daftar_rencana['0']->noWithIndent ?? null;
        $pengajuan = DB::select( "SELECT * FROM list_pengajuan WHERE id=?", [$id_listpengajuan]);
        $id_pengajuan = $pengajuan['0']->id_pengajuan;
        $id_kelompok = $pengajuan['0']->id_kelompok;
        $kasbank = DB::select( "SELECT * FROM kasbank");
        $induk = DB::select( "SELECT * FROM master_kelompok_kegiatan WHERE id_kelompok='$id_kelompok'");
        $nama_induk = $induk['0']->nama ?? '-';
        $nominal = $pengajuan['0']->nominal_pengajuan;
        $departemen = DB::select( "SELECT * FROM departemen ORDER BY id DESC");
        return view('pertanggungjawaban/detailPertanggungjawaban',
            [
                'departemen'=>$departemen,
                'id_listpengajuan'=>$id_listpengajuan,
                'id_pengajuan'=>$id_pengajuan,
                'nama_induk'=>$nama_induk,
                'amount_pengajuan'=>number_format($nominal, 0, ',', '.'),
                'keterangan'=>$pengajuan['0']->keterangan,
                'noWithIndent'=>$noWithIndent,

            ]
        );
    }

    public function changePertanggungjawaban(Request $request){
        $id_listpengajuan = $request->id;
        $this->accessiblePengajuanOrAbort($this->listPengajuanOrAbort($id_listpengajuan)->id_pengajuan);
        $pengajuan = DB::select( "SELECT * FROM list_pengajuan WHERE id=?", [$id_listpengajuan]);
        $id_pengajuan = $pengajuan['0']->id_pengajuan;
        $id_subinduk = $pengajuan['0']->id_daftar;
        $daftar_rencana = DB::select( "SELECT * FROM master_daftar_rencana WHERE id_daftar='$id_subinduk'");
        $noWithIndent = $daftar_rencana['0']->noWithIndent ?? null;
        $cek_pertanggungjawaban = DB::select( "SELECT * FROM pertanggungjawaban WHERE id_listpengajuan=?", [$id_listpengajuan]);
        abort_if(empty($cek_pertanggungjawaban), 404);
        $id_pertanggungjawaban = $cek_pertanggungjawaban['0']->id;
        $detail_pertanggungjawaban = DB::select( "SELECT * FROM detail_pertanggungjawaban WHERE id_pertanggungjawaban='$id_pertanggungjawaban'");
        $pertanggungjawaban = DB::select( "SELECT * FROM pertanggungjawaban WHERE id='$id_pertanggungjawaban'");
        $kasbank = DB::select( "SELECT * FROM kasbank");
        $id_kelompok = $pengajuan['0']->id_kelompok;
        $detail = \App\Detail_pertanggungjawaban::where('id_pertanggungjawaban', $id_pertanggungjawaban)->get();
        $departemen = DB::select( "SELECT * FROM departemen ORDER BY id DESC");
        $induk = DB::select( "SELECT * FROM master_kelompok_kegiatan WHERE id_kelompok='$id_kelompok'");
        $nama_induk = $induk['0']->nama ?? '-';
        $nominal = $pengajuan['0']->nominal_pengajuan;
        return view('pertanggungjawaban/changePertanggungjawaban',[
            'departemen'=>$departemen,
            'id_listpengajuan'=>$id_listpengajuan,
            'id_pengajuan'=>$id_pengajuan,
            'pertanggungjawaban'=>$pertanggungjawaban,
            'detail' =>$detail,            
            'nama_induk'=>$nama_induk,
            'amount_pengajuan'=>number_format($nominal, 0, ',', '.'),
            'detail_pertanggungjawaban'=>$detail_pertanggungjawaban,
            'noWithIndent'=>$noWithIndent
        ]);
    }

    public function fetchData(Request $request,$id) {

        if($request->ajax())
        {
            $laporan = Pertanggungjawaban::findOrFail($id);
            $this->accessiblePengajuanOrAbort($laporan->id_pengajuan);
            $data = DB::table('detail_pertanggungjawaban')->select('detail_pertanggungjawaban.*','departemen.nama_departemen')->join('departemen','detail_pertanggungjawaban.id_departemen','departemen.id_dep')->where('id_pertanggungjawaban',$id)->orderBy('detail_pertanggungjawaban.id','asc')->get();
            echo json_encode($data);
        }
    }


    public function addPertanggungjawaban(Request $request){
          $id = $request->id;
          $this->accessiblePengajuanOrAbort($id);
          $pengajuan = DB::select( "SELECT *FROM pengajuan WHERE id=?", [$id]);
          $id_user = $pengajuan['0']->id_user;
          $user = User::findOrFail($id_user);
          $id_project = $pengajuan['0']->id_project;
          $project = Master_project::findOrFail($id_project);
          $list_pengajuan = DB::select( "SELECT *, master_kelompok_kegiatan.nama AS nama_kelompok, master_daftar_rencana.nama AS nama_daftar FROM list_pengajuan LEFT JOIN master_kelompok_kegiatan ON list_pengajuan.id_kelompok=master_kelompok_kegiatan.id_kelompok LEFT JOIN master_daftar_rencana ON list_pengajuan.id_daftar=master_daftar_rencana.id_daftar WHERE id_pengajuan=?", [$id]);
          $kasbank = DB::select( "SELECT * FROM kasbank");
          $departemen = DB::select( "SELECT * FROM departemen ORDER BY id DESC");
          return view('pertanggungjawaban/addPertanggungjawabancopy',['id'=>$id,'list_pengajuan'=>$list_pengajuan,'kasbank'=>$kasbank,'pengajuan'=>$pengajuan,'departemen'=>$departemen,'user'=>$user,'project'=>$project]);
    }

    private function fail($message)
    {
        throw new HttpResponseException(response()->json(['errors' => [$message]], 422));
    }

    /** Karyawan hanya boleh membuka/mengisi pertanggungjawaban dari pengajuannya sendiri. */
    private function accessiblePengajuanOrAbort($id)
    {
        $pengajuan = Pengajuan::find($id);
        abort_unless($pengajuan, 404, 'Pengajuan tidak ditemukan.');
        abort_if(
            JabatanClassifier::isEmployeeLike(Auth::user()->jabatan) && (int) $pengajuan->id_user !== (int) Auth::id(),
            403
        );

        return $pengajuan;
    }

    private function listPengajuanOrAbort($id)
    {
        $list = Listpengajuan::find($id);
        abort_unless($list, 404, 'Rincian pengajuan tidak ditemukan.');

        return $list;
    }

    private function ensureEditable($id_pengajuan)
    {
        if (Finish_pertanggungjawaban::where('id_pengajuan', $id_pengajuan)->exists()) {
            $this->fail('Pertanggungjawaban sudah diselesaikan sehingga tidak bisa diubah lagi.');
        }
    }

    /**
     * users.departmentId berisi PK lokal (departemen.id), sedangkan detail_pertanggungjawaban
     * dibaca dengan join ke departemen.id_dep. Terjemahkan supaya barisnya tidak hilang saat ditampilkan.
     */
    private function accurateDepartmentId($id_user)
    {
        return DB::table('users')->join('departemen', 'users.departmentId', '=', 'departemen.id')
            ->where('users.id', $id_user)->value('departemen.id_dep');
    }

    /** Simpan bukti beserta nominalnya; ekstensi file diambil dari isi file, bukan nama kiriman browser. */
    private function saveEvidence(Request $request, $pertanggungjawaban, $list, $id_user)
    {
        $id_departemen = $this->accurateDepartmentId($id_user);
        $noWithIndent = DB::table('master_daftar_rencana')->where('id_daftar', $list->id_daftar)->value('noWithIndent');

        foreach ($request->file('images', []) as $index => $file) {
            $nominal = (int) preg_replace('/\D/', '', explode(',', (string) ($request->nominal_realisasi[$index] ?? ''))[0]);
            if ($nominal <= 0) {
                $this->fail('Nominal realisasi wajib diisi untuk setiap file bukti.');
            }

            $name = uniqid('pj_', true) . '.' . $file->guessExtension();
            $file->move(public_path('images/pertanggungjawaban'), $name);

            DB::table('detail_pertanggungjawaban')->insert([
                'id_pertanggungjawaban' => $pertanggungjawaban->id,
                'nominal_realisasi' => $nominal,
                'id_departemen' => $id_departemen,
                'id_listpengajuan' => $list->id,
                'id_pengajuan' => $list->id_pengajuan,
                'noWithIndent' => $noWithIndent,
                'images' => $name,
                'amountType' => 'DEBIT',
                'status_tambahan' => 0,
                'subsidiaryType' => 'EMPLOYEE',
                'created_by' => Auth::user()->username,
                'updated_by' => '-',
            ]);
        }
    }

    public function store(request $request){
        $error = Validator::make($request->all(), [
            'id_listpengajuan'    =>  'required',
            'deskripsi'    =>  'required',
            'images' => 'required|array',
            'images.*' => 'nullable|file|mimes:jpg,jpeg,png,pdf,mp4',
        ]);

        if($error->fails())
        {
            return response()->json(['errors' => $error->errors()->all()]);
        }

        $list = $this->listPengajuanOrAbort($request->id_listpengajuan);
        $pengajuan = $this->accessiblePengajuanOrAbort($list->id_pengajuan);

        DB::transaction(function () use ($request, $list, $pengajuan) {
            Listpengajuan::whereKey($list->id)->lockForUpdate()->first();
            $this->ensureEditable($pengajuan->id);
            if (Pertanggungjawaban::where('id_listpengajuan', $list->id)->exists()) {
                $this->fail('Kegiatan ini sudah dilaporkan. Gunakan tombol ubah untuk menambah bukti.');
            }

            $pertanggungjawaban = Pertanggungjawaban::create([
                'id_pengajuan' => $pengajuan->id,
                'id_listpengajuan' => $list->id,
                'deskripsi' => $request->deskripsi,
                'created_by' => Auth::user()->username
            ]);
            $this->saveEvidence($request, $pertanggungjawaban, $list, $pengajuan->id_user);
            $list->update(['status_pertanggungjawaban' => 1]);
        });

        return response()->json(['success' => 'Data Added successfully.']);
    }

    public function change(request $request){
        $error = Validator::make($request->all(), [
            'id_pertanggungjawaban'    =>  'required',
            'deskripsi'    =>  'required',
            'images' => 'array',
            'images.*' => 'nullable|file|mimes:jpg,jpeg,png,pdf,mp4',
        ]);

        if($error->fails())
        {
            return response()->json(['errors' => $error->errors()->all()]);
        }

        $pertanggungjawaban = Pertanggungjawaban::find($request->id_pertanggungjawaban);
        abort_unless($pertanggungjawaban, 404, 'Pertanggungjawaban tidak ditemukan.');
        $list = $this->listPengajuanOrAbort($pertanggungjawaban->id_listpengajuan);
        $pengajuan = $this->accessiblePengajuanOrAbort($list->id_pengajuan);

        DB::transaction(function () use ($request, $pertanggungjawaban, $list, $pengajuan) {
            $this->ensureEditable($pengajuan->id);
            $pertanggungjawaban->update([
                'deskripsi' => $request->deskripsi,
                'updated_by' => Auth::user()->username
            ]);
            // Bukti baru masuk ke laporan yang sedang diubah (dulu: ke laporan terbaru milik siapa pun).
            $this->saveEvidence($request, $pertanggungjawaban, $list, $pengajuan->id_user);
            $list->update(['status_pertanggungjawaban' => 1, 'updated_by' => Auth::user()->username]);
        });

        return response()->json(['success' => 'Data Added successfully.']);
    }

    public function finish(Request $request)
    {
        $pengajuan = $this->accessiblePengajuanOrAbort($request->id_pengajuan);

        // Dihitung dari data tersimpan, bukan dari field hidden di form.
        $dilaporkan = (float) DB::table('detail_pertanggungjawaban')->where('id_pengajuan', $pengajuan->id)->where('status_tambahan', 0)->sum('nominal_realisasi');
        $sisa = (float) $pengajuan->nominal_pengajuan - $dilaporkan;

        $wajib = $sisa == 0.0 ? 'nullable' : 'required';
        $error = Validator::make($request->all(), [
            'metode'    =>  $wajib,
            'sumber'    =>  $wajib,
            'tanggal_pertanggungjawaban'    =>  'required|date_format:d-m-Y',
            'judul'    =>  'required',
        ]);
        if($error->fails())
        {
            return response()->json(['errors' => $error->errors()->all()]);
        }

        try {
            DB::transaction(function () use ($request, $pengajuan, $sisa) {
                Pengajuan::whereKey($pengajuan->id)->lockForUpdate()->first();
                $this->ensureEditable($pengajuan->id);
                if (Listpengajuan::where('id_pengajuan', $pengajuan->id)->where('status_pertanggungjawaban', '!=', '1')->exists()) {
                    $this->fail('Lengkapi laporan semua kegiatan terlebih dahulu.');
                }

                $baris = [
                    'id_pertanggungjawaban' => 0,
                    'images' => "no images",
                    'id_departemen' => $this->accurateDepartmentId($pengajuan->id_user),
                    'id_listpengajuan' => 0,
                    'id_pengajuan' => $pengajuan->id,
                    'status_tambahan' => 1,
                    'subsidiaryType' => 'EMPLOYEE',
                    'created_by' => Auth::user()->username
                ];
                Detail_pertanggungjawaban::insert([
                    $baris + ['nominal_realisasi' => $pengajuan->nominal_pengajuan, 'amountType' => 'CREDIT', 'noWithIndent' => 12005],
                    $baris + ['nominal_realisasi' => $sisa, 'amountType' => 'DEBIT', 'noWithIndent' => $request->sumber],
                ]);

                $pengajuan->update(['pj_status' => 0]);

                Finish_pertanggungjawaban::create([
                    'id_pengajuan' => $pengajuan->id,
                    'jenis_pengembalian' => $sisa < 0 ? 'kurang' : 'sisa',
                    'metode' => (string) $request->metode,
                    'sumber' => (string) $request->sumber,
                    'created_by' => Auth::user()->username,
                    'nominal_sisa' => $sisa,
                    'tanggal' => Carbon::createFromFormat('d-m-Y', $request->tanggal_pertanggungjawaban)->format('Y-m-d'),
                    'judul' => $request->judul
                ]);
            });
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Pertanggungjawaban gagal disimpan', ['id_pengajuan' => $pengajuan->id, 'error' => $e->getMessage()]);

            return response()->json(['errors' => ['Pertanggungjawaban gagal disimpan. Silakan coba lagi.']], 500);
        }

        return response()->json(['success' => 'Data Added successfully.']);
    }

    public function deleteData(Request $request) {
        $detail = DB::table('detail_pertanggungjawaban')->where('id', $request->id)->first();
        abort_unless($detail, 404);
        $this->accessiblePengajuanOrAbort($detail->id_pengajuan);
        $this->ensureEditable($detail->id_pengajuan);

        DB::table('detail_pertanggungjawaban')->where('id', $detail->id)->delete();

        return response()->json(['success' => 'Data Dihapus!']);
    }

    function approve(Request $request, $id) {
        $data = Pengajuan::where('id',$id)->first();
        if (!$data) {
            return redirect()->back()->withErrors(['Data pengajuan tidak ditemukan.']);
        }

        $jabatan = auth()->user()->jabatan;
        $isSuperadmin = in_array($jabatan, ['superadmin', 'admin'], true);

        $tahap = [
            0 => ['Direktur Operasional', 'pj_operasional'],
            1 => ['Finance', 'pj_finance'],
            2 => ['Owner', 'pj_owner'],
        ][(int) $data->pj_status] ?? null;

        $disetujui = $tahap && ($jabatan == $tahap[0] || $isSuperadmin)
            && Finish_pertanggungjawaban::where('id_pengajuan', $data->id)->exists()
            && Pengajuan::whereKey($data->id)->where('pj_status', $data->pj_status)->update([
                'pj_status' => $data->pj_status + 1,
                $tahap[1] => auth()->user()->name,
                $tahap[1].'_at' => now(),
            ]);

        if (!$disetujui) {
            return redirect()->back()->withErrors(['Pertanggungjawaban ini belum bisa Anda setujui pada tahap sekarang.']);
        }

        return redirect()->back()->with(['success' => 'Pertanggungjawaban berhasil disetujui']);
    }


}
