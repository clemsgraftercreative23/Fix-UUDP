<?php

namespace App\Http\Controllers;

use App\User;
use App\Support\JabatanClassifier;
use Illuminate\Http\Request;
use Validator;
use DataTables;
use Auth;
use DB;

class UseraplikasiController extends Controller
{

    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware(function ($request, $next) {
            abort_unless(JabatanClassifier::isAdmin(auth()->user()->jabatan ?? null), 403);

            return $next($request);
        });
    }
    
    public function index(Request $request)
    {
        $user = DB::select( "SELECT *, users.id FROM users LEFT JOIN departemen ON users.departmentId = departemen.id WHERE jabatan='superadmin' OR jabatan='Owner' OR jabatan='Finance' OR jabatan='Finance Supervisor' OR jabatan='Direktur Operasional'  OR jabatan='Direktur Utama'" );  
        return view('user/index',['user'=>$user]);
    }

    public function add_user()
    {
         $user = DB::select( "SELECT * FROM users" );
         $departemen = DB::select( "SELECT * FROM departemen ORDER BY nama_departemen ASC" );
         
        return view('user/add_user',['user'=>$user, 'departemen' => $departemen]);
    }

    public function edit_useraplikasi($id)
    {
        $us = DB::select( "SELECT * FROM users WHERE id=?", [$id] );  
        $user = DB::select( "SELECT * FROM users" );  
        $departemen = DB::select( "SELECT * FROM departemen ORDER BY nama_departemen ASC" );
        
        return view('user/edit_user',['user'=>$user, 'us'=>$us, 'departemen' => $departemen]);
    }
    

    public function edit($id)
    {
        if(request()->ajax())
        {
            $data = User::findOrFail($id);
            return response()->json(['data' => $data]);
        }
    }

    public function update(Request $request)
    {

        $form_data = array(
            'jabatan'        =>  $request->jabatan,
            'departmentId'        =>  $request->departmentId,
        );

        User::whereId($request->hidden_id)->update($form_data);
        return response()->json(['success' => 'Data is successfully updated']);
    }

    public function remove_jabatan(Request $request)
    {
        // Restore employee role. Setting jabatan to '-' leaves the user with no sidebar
        // menu and the UI incorrectly labels them as "Admin".
        $form_data = array(
            'jabatan'        =>  'karyawan',
        );

        User::whereId($request->hidden_id)->update($form_data);
        return response()->json(['success' => 'Data is successfully updated']);
    }

    
   

    public function fillEmployee($id)
    {
         $qry = DB::table('users')->where('username',$id)->pluck('id'); 
         $id_user = $qry['0'];

        if(request()->ajax())
        {
            $data = User::findOrFail($id_user);
            return response()->json(['data' => $data]);
        }
    }

}
