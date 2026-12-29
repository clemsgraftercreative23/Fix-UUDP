<?php

namespace App\Http\Controllers;


use App\Saldoharian;
use Illuminate\Http\Request;
use Validator;
use DataTables;
use Auth;
use DB;
use Hash;
use Illuminate\Support\Carbon;

class SaldoharianController extends Controller
{

    public function __construct()
    {
        $this->middleware(['auth', 'admin']);
    }

    public function index () {
    	$saldo = DB::select( "SELECT * FROM saldoharian");
    	$bank = DB::select( "SELECT * FROM listkasbank WHERE kode_list='11200'");
        return view('saldo.index',['saldo'=>$saldo,'bank'=>$bank]);
    }

    public function store(Request $request)
    {
        $rules = array(
            'tanggal'    =>  'required|date_format:d/m/Y',
            'saldo'     =>  'required',
            'bank'     =>  'required',
        );

        $error = Validator::make($request->all(), $rules);

        if($error->fails())
        {
            return response()->json(['errors' => $error->errors()->all()]);
        }

        // Form memakai dd/mm/yyyy; strtotime() membacanya sebagai mm/dd (atau gagal jadi 1970-01-01).
        $tgl = Carbon::createFromFormat('d/m/Y', $request->tanggal)->format('Y-m-d');

        $form_data = array(
            'tanggal'        =>  $tgl,
            'saldo'         =>  preg_replace('/\D/', '', $request->saldo),
            'bank'         =>  $request->bank,
            'created_by'         => Auth::user()->username,
            'updated_by'         =>  "-"
        );

        Saldoharian::create($form_data);
        return response()->json(['success' => 'Data Added successfully.']);
    }

    public function destroy($id)
    {
        $data = Saldoharian::findOrFail($id);
        $data->delete();
        return response()->json(['success' => 'Data Deleted successfully.']);
    }
    
}
