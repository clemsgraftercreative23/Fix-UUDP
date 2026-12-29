<?php

namespace App\Http\Controllers;

use App\Master_project;
use App\Master_kelompok_kegiatan;
use App\Budgetproject;
use App\Services\Accurate\AccurateApiTokenClient;
use App\Services\Accurate\AccurateRequest;
use Illuminate\Http\Request;
use Validator;
use DataTables;
use Auth;
use DB;
use Hash;
use Illuminate\Support\Facades\Log;

class ProjectController extends Controller
{

    public function __construct()
    {
        $this->middleware(['auth', 'admin']);
    }
    
    public function index()
    {
		$project = DB::select( "SELECT master_project.*,COALESCE(sum(budgetproject.limit),0) as total  FROM 
							master_project LEFT JOIN budgetproject ON master_project.id=budgetproject.id_proyek group by   
							master_project.id"
					); 		
        return view('master_project.index',['project'=>$project]);
    }

    /** Data project yang dikirim ke Accurate. */
    private function accuratePayload(Request $request): array
    {
        return [
            'no' => $request->no_project,
            'name' => $request->nama,
            'description' => $request->keterangan,
        ];
    }

    private function accurateFailed(\Throwable $e)
    {
        Log::error('Sinkron project ke Accurate gagal', ['error' => $e->getMessage()]);

        return response()->json(['errors' => [$e->getMessage()]]);
    }

    public function store(Request $request)
    {
        try {
            AccurateRequest::send('POST', '/accurate/api/project/save.do', $this->accuratePayload($request));
        } catch (\Throwable $e) {
            return $this->accurateFailed($e);
        }

		return response()->json(['success' => 'Data is successfully saved']);
    }

     public function edit($id)
    {
        if(request()->ajax())
        {
            $data = Master_project::findOrFail($id);
            return response()->json(['data' => $data]);
        }
    }

    public function update(Request $request)
    {
        $suffix = $request->cekpost == 'edit' ? '_edit' : '';
        $budgets = [];
        foreach ((array) $request->input('id_kelompok' . $suffix) as $i => $idKelompok) {
            if ($idKelompok === null || $idKelompok === '') {
                continue;
            }
            $budgets[] = [
                'id_proyek' => $request->idmain,
                'id_kelompok' => $idKelompok,
                'id_daftar' => $request->input('id_daftar' . $suffix)[$i] ?? null,
                'limit' => preg_replace("/[^0-9]/", "", $request->input('limit' . $suffix)[$i] ?? ''),
            ];
        }

        try {
            // Budget lokal dan Accurate berhasil bersama atau batal bersama.
            DB::transaction(function () use ($request, $budgets) {
                if ($request->cekpost == 'edit') {
                    Budgetproject::where('id_proyek', $request->idmain)->delete();
                }
                if (in_array($request->cekpost, ['add', 'edit'], true)) {
                    foreach ($budgets as $row) {
                        $budget = new Budgetproject;
                        foreach ($row as $kolom => $nilai) {
                            $budget->$kolom = $nilai;
                        }
                        $budget->save();
                    }
                }

                AccurateRequest::send('POST', '/accurate/api/project/save.do?id=' . urlencode($request->hidden_id), $this->accuratePayload($request));
            });
        } catch (\Throwable $e) {
            return $this->accurateFailed($e);
        }

		return response()->json(['success' => 'Data is successfully saved']);
    }

    public function syncProject() {
        $client = new AccurateApiTokenClient();
        if (!$client->isConfigured()) {
            return response()->json(['errors' => $client->configurationErrorMessages()], 422);
        }

        $basePath = '/accurate/api/project/list.do?sp.pageSize=100';
        $firstPageResponse = $client->request('GET', $basePath);
        if (!($firstPageResponse['ok'] ?? false)) {
            return response()->json(['errors' => ['Gagal mengambil data project dari Accurate.']], 422);
        }

        $data = json_decode((string) ($firstPageResponse['body'] ?? ''), true);
        if (!is_array($data)) {
            return response()->json(['errors' => ['Response Accurate tidak valid.']], 422);
        }

        $totalPage = isset($data['sp']['pageCount']) ? (int) $data['sp']['pageCount'] : 1;
        if ($totalPage < 1) {
            $totalPage = 1;
        }

        for ($page = 1; $page <= $totalPage; $page++) {
            $pagePath = $basePath . '&sp.page=' . $page;
            $pageResponse = $client->request('GET', $pagePath);
            if (!($pageResponse['ok'] ?? false)) {
                continue;
            }

            $record = json_decode((string) ($pageResponse['body'] ?? ''), true);
            if (!isset($record['d']) || !is_array($record['d'])) {
                continue;
            }

            foreach ($record['d'] as $item) {
                if (!isset($item['id'])) {
                    continue;
                }

                if (Master_project::where('id_project', '=', $item['id'])->exists()) {
                    DB::table('master_project')
                        ->where('id_project', $item['id'])
                        ->update([
                            'no_project' => isset($item['no']) ? $item['no'] : null,
                            'keterangan' => isset($item['description']) ? $item['description'] : null,
                            'nama' => isset($item['name']) ? $item['name'] : null,
                        ]);
                } else {
                    Master_project::create([
                        'no_project' => isset($item['no']) ? $item['no'] : null,
                        'keterangan' => isset($item['description']) ? $item['description'] : null,
                        'nama' => isset($item['name']) ? $item['name'] : null,
                        'id_project' => $item['id'],
                    ]);
                }
            }
        }

        return response()->json(['success' => 'Data is successfully updated']);
    }

    public function destroy($id)
    {
        $project = Master_project::where('id_project', $id)->first();
        if (!$project) {
            return response()->json(['errors' => ['Project tidak ditemukan.']]);
        }
        if (DB::table('pengajuan')->where('id_project', $project->id)->exists()
            || DB::table('reimbursement')->where('id_project', $project->id)->exists()) {
            return response()->json(['errors' => ['Project sudah dipakai di pengajuan/reimbursement sehingga tidak bisa dihapus.']]);
        }

        try {
            AccurateRequest::send('DELETE', '/accurate/api/project/delete.do?id=' . urlencode($id));
        } catch (\Throwable $e) {
            return $this->accurateFailed($e);
        }
        $project->delete();

		return response()->json(['success' => 'Data is successfully deleted']);
    }

    public function getProject(Request $request){
	    $id = $request->id;
	    $project = Master_project::find($id);
	    $kelompok = DB::select( "SELECT * FROM master_kelompok_kegiatan"); 
	    $daftar = DB::select( "SELECT * FROM master_daftar_rencana"); 
	    $cekBudget =  \DB::table('budgetproject')->where('id_proyek',$id)->count();
	    $listBudget = DB::select( "SELECT * FROM budgetproject WHERE id_proyek = ?", [$id]); 
	    return view('master_project/detailproject',['id'=>$id,'kelompok'=>$kelompok,'daftar'=>$daftar,'cekBudget'=>$cekBudget,'listBudget'=>$listBudget,'project'=>$project]);
	}


    public function getKelompok($id) {
    	// $qry = master_kelompok_kegiatan::where('id', $id)->get()->pluck('id_kelompok');
    	// $id_kelompok = $qry['0'];
        $daftar = DB::table("master_daftar_rencana")->where("id_kelompok",$id)->pluck("nama","id_daftar");
        return json_encode($daftar);
    }
    
}
