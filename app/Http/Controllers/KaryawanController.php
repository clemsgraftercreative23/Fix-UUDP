<?php

namespace App\Http\Controllers;

use App\User;
use App\Support\JabatanClassifier;
use Illuminate\Http\Request;
use Validator;
use DataTables;
use Auth;
use DB;
use Hash;
use App\Services\Accurate\AccurateApiTokenClient;

class KaryawanController extends Controller
{

    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware(function ($request, $next) {
            abort_unless(JabatanClassifier::isAdmin(auth()->user()->jabatan ?? null), 403);

            return $next($request);
        })->except(['profile', 'update']);
    }

 	public function index () {
    	$karyawan = DB::select( "SELECT * FROM users WHERE jabatan!='superadmin'");
        return view('karyawan.index',['karyawan'=>$karyawan]);
    }

    public function store() {
        $client = new AccurateApiTokenClient();
        if (!$client->isConfigured()) {
            return response()->json(['errors' => $client->configurationErrorMessages()], 422);
        }

        $firstPageResponse = $client->request('GET', '/accurate/api/employee/list.do?sp.pageSize=100');
        if (!($firstPageResponse['ok'] ?? false)) {
            return response()->json(['errors' => ['Gagal mengambil data karyawan dari Accurate.']], 422);
        }

        $data = json_decode((string) ($firstPageResponse['body'] ?? ''), true);
        $totalPage = isset($data['sp']['pageCount']) ? (int) $data['sp']['pageCount'] : 1;
        if ($totalPage < 1) {
            $totalPage = 1;
        }

		$listUrl = [];
		$listData = [];
		for($i = 1; $i <= $totalPage;$i++) {
			$baseUrl = "/accurate/api/employee/list.do?sp.pageSize=100&sp.page=".$i;
			$recordResponse = $client->request('GET', $baseUrl);
            if (!($recordResponse['ok'] ?? false)) {
                continue;
            }
			$listUrl[] = $baseUrl;
			$record = json_decode((string) ($recordResponse['body'] ?? ''), true);
            if (isset($record['d']) && is_array($record['d'])) {
			    $listData = array_merge($listData, $record['d']);
            }
		}
		$karyawan = json_decode(json_encode($listData), true);
		$jabatan = 'karyawan';
		// echo "<pre>";
		// print_r($data['d']);
		// echo "</pre>";
        $syncErrors = [];
        $syncedCount = 0;

		foreach ($karyawan as $item ) {
            if (!isset($item['id'])) {
                continue;
            }
			$detailResponse = $client->request('GET', '/accurate/api/employee/detail.do?id='.$item['id']);
            if (!($detailResponse['ok'] ?? false)) {
                continue;
            }
			$key = json_decode((string) ($detailResponse['body'] ?? ''), true);
            $key = isset($key['d']) && is_array($key['d']) ? $key['d'] : [];
            if (empty($key) || empty($key['number'])) {
                continue;
            }

            $employeeLabel = $key['number'] . (isset($key['name']) ? ' (' . $key['name'] . ')' : '');

            try {
                $fields = $this->mapAccurateEmployeeFields($key, $jabatan);
                $existingUser = User::where('idKaryawan', '=', $key['number'])->first();

                if ($existingUser) {
                    unset($fields['password'], $fields['jabatan'], $fields['username'], $fields['idKaryawan'], $fields['optLock']);
                    // Accurate kosong / departemen belum ada di lokal: jangan timpa departemen yang sudah diisi manual.
                    if ($fields['departmentId'] === null) {
                        unset($fields['departmentId']);
                    }
                    $existingUser->update($fields);
                } else {
                    User::create($fields);
                }
                $syncedCount++;
            } catch (\Throwable $exception) {
                $syncErrors[] = $this->formatSyncError($employeeLabel, $exception);
            }
		}

        if ($syncedCount === 0 && !empty($syncErrors)) {
            return response()->json(['errors' => $syncErrors], 422);
        }

        if (!empty($syncErrors)) {
            return response()->json([
                'success' => 'Data is successfully updated',
                'warnings' => $syncErrors,
            ]);
        }

		return response()->json(['success' => 'Data is successfully updated']);
    }

    private function accurateField(array $key, $field, $default = null)
    {
        if (!array_key_exists($field, $key) || $key[$field] === null || $key[$field] === '') {
            return $default;
        }

        return $key[$field];
    }

    /**
     * Accurate mengirim ID departemen miliknya (departemen.id_dep), sedangkan seluruh aplikasi
     * membaca users.departmentId sebagai PK lokal (departemen.id). Terjemahkan di sini.
     */
    private function resolveLocalDepartmentId($accurateDepartmentId)
    {
        if ($accurateDepartmentId === null || $accurateDepartmentId === '') {
            return null;
        }

        $localId = DB::table('departemen')->where('id_dep', $accurateDepartmentId)->value('id');

        return $localId !== null ? $localId : null;
    }

    private function resolveSyncEmail($email, $idKaryawan)
    {
        if ($email === null || $email === '') {
            return null;
        }

        $conflictQuery = User::where('email', $email);
        if ($idKaryawan !== null && $idKaryawan !== '') {
            $conflictQuery->where('idKaryawan', '!=', $idKaryawan);
        }

        if ($conflictQuery->exists()) {
            return null;
        }

        return $email;
    }

    private function formatSyncError($employeeLabel, \Throwable $exception)
    {
        $message = $exception->getMessage();
        if (strpos($message, 'users_email_unique') !== false) {
            return 'Karyawan ' . $employeeLabel . ': email sudah digunakan akun lain, data disimpan tanpa email.';
        }

        return 'Gagal sinkron karyawan ' . $employeeLabel . '.';
    }

    private function mapAccurateEmployeeFields(array $key, $jabatan = null)
    {
        $idKaryawan = $this->accurateField($key, 'number');
        $email = $this->resolveSyncEmail($this->accurateField($key, 'email'), $idKaryawan);

        $fields = [
            'name' => $this->accurateField($key, 'name', ''),
            'email' => $email,
            'phoneNumber' => $this->accurateField($key, 'mobilePhone'),
            'resignMonth' => $this->accurateField($key, 'resignMonth'),
            'departmentId' => $this->resolveLocalDepartmentId($this->accurateField($key, 'departmentId')),
            'joinDateView' => $this->accurateField($key, 'joinDateView', '-'),
            'resignYear' => $this->accurateField($key, 'resignYear'),
            'bankName' => $this->accurateField($key, 'bankName', '-'),
            'contactInfoId' => $this->accurateField($key, 'contactInfoId', '-'),
            'startMonthPayment' => $this->accurateField($key, 'startMonthPayment', '0'),
            'nikNo' => $this->accurateField($key, 'nikNo'),
            'addressId' => $this->accurateField($key, 'addressId', '-'),
            'joinDate' => $this->accurateField($key, 'joinDate', '-'),
            'salesmanUserId' => $this->accurateField($key, 'salesmanUserId'),
            'nettoIncomeBefore' => $this->accurateField($key, 'nettoIncomeBefore', '0'),
            'pphBefore' => $this->accurateField($key, 'pphBefore', '0'),
            'posRoleId' => $this->accurateField($key, 'posRoleId'),
            'startYearPayment' => $this->accurateField($key, 'startYearPayment', '0'),
            'bankAccountName' => $this->accurateField($key, 'bankAccountName', '-'),
            'employeeTaxStatus' => $this->accurateField($key, 'employeeTaxStatus', '-'),
            'bankAccount' => $this->accurateField($key, 'bankAccount', '-'),
            'branchId' => $this->accurateField($key, 'branchId', ''),
            'bankCode' => $this->accurateField($key, 'bankCode', '-'),
            'domisiliType' => $this->accurateField($key, 'domisiliType', '-'),
            'calculatePtkp' => $this->accurateField($key, 'calculatePtkp', '0'),
            'pph' => $this->accurateField($key, 'pph', '0'),
            'npwpNo' => $this->accurateField($key, 'npwpNo', '-'),
            'suspended' => $this->accurateField($key, 'suspended', '0'),
            'employeeWorkStatus' => $this->accurateField($key, 'employeeWorkStatus', '-'),
            'salesman' => $this->accurateField($key, 'salesman', '0'),
            'resign' => $this->accurateField($key, 'resign', '0'),
        ];

        $fields['jabatan'] = $jabatan;
        $fields['password'] = Hash::make('12345678');
        $fields['username'] = $idKaryawan;
        $fields['idKaryawan'] = $idKaryawan;
        $fields['optLock'] = $this->accurateField($key, 'optLock', '0');

        return $fields;
    }

    /** Username dipakai untuk login, jadi tidak boleh sama dengan akun lain. Hanya dicek kalau diubah. */
    private function usernameRule(Request $request, $user)
    {
        if (!$request->username || $request->username == ($user->username ?? null)) {
            return [];
        }

        return ['username' => 'unique:users,username'];
    }

    public function update(Request $request)
    {   
        $rules = ['email' => 'nullable|unique:users,email,' . auth()->id()] + $this->usernameRule($request, auth()->user());
        if ($request->password != "") {
            $rules += ['password' => 'min:8|not_in:12345678|same:repassword'];
        }
        $request->validate($rules, [
            'email.unique' => 'This email is already used by another account.',
            'username.unique' => 'This username is already used by another account.',
            'password.min' => 'Password must be at least 8 characters.',
            'password.not_in' => 'Please choose a password other than the default one.',
            'password.same' => 'The password confirmation does not match.',
        ]);

		$data = [
			'username' => $request->username ?: auth()->user()->username,
			'name' => $request->name ?: auth()->user()->name,
			'nik' => $request->nik,
			'email' => $request->email,
			'bankAccount' => $request->bankAccount,
			'phoneNumber' => $request->phoneNumber,
			'bankName' => $request->bankName,
			'npwpNo' => $request->npwpNo,
			'departmentId' => $request->departmentId,
			'vehicleNo' => $request->vehicleNo,
		];

		if($request->password != "" && $request->password != null) {
			$data['password'] = Hash::make($request->password);
			$data['status_password'] = 1;
		}

        // Profile page: always the logged-in user, never the id from the form.
        User::whereId(auth()->id())->update($data);
		return redirect()->back()->with(['success' => 'Data is successfully saved']);
		// return response()->json(['success' => 'Data is successfully saved']);    
    }
    
    public function updateKaryawan(Request $request)
    {   
        $karyawan = $request->username ? User::find((int) $request->id) : null;
        $request->validate(['email' => 'nullable|unique:users,email,' . (int) $request->id] + $this->usernameRule($request, $karyawan), [
            'email.unique' => 'This email is already used by another account.',
            'username.unique' => 'This username is already used by another account.',
        ]);

        // Atasan boleh belum dipilih.
        $nama_approval = User::whereKey($request->id_approval)->value('name');

        $data = [
            'id' => $request->id,
            'id_approval' => $request->id_approval,
            'nama_approval' => $nama_approval,
            'username' => $request->username ?: ($karyawan->username ?? User::whereKey($request->id)->value('username')),
            'name' => $request->name,
            'nik' => $request->nik,
            'email' => $request->email,
            'phoneNumber' => $request->phoneNumber,
            'joinDate' => $request->joinDate,
            'bankName' => $request->bankName,
            'bankAccount' => $request->bankAccount,
            'npwpNo' => $request->npwpNo,
            'employeeWorkStatus' => $request->employeeWorkStatus,
            'departmentId' => $request->departmentId,
            'vehicleNo' => $request->vehicleNo,
        ];

		if($request->password != "") {
		    $data['password'] = Hash::make($request->password);
		}

        User::whereId($request->id)->update($data);
		return redirect('karyawan')->with(['success' => 'Profile Berhasil disimpan']);
    }

    public function show($id){
        $karyawan = DB::select( "SELECT *,users.id AS id FROM users LEFT JOIN departemen ON users.departmentId = departemen.id WHERE users.id = ?", [$id]);
        $approval = DB::select( "SELECT * FROM users WHERE jabatan='Direktur Operasional'");
        $departemen = DB::select( "SELECT * FROM departemen ORDER BY nama_departemen ASC");
        
        return view('karyawan.detail',['karyawan'=>$karyawan, 'approval' => $approval, 'departemen' => $departemen]);
    }
    public function pro(){

      $id_user = Auth::user()->id;
      $karyawan = DB::select( "SELECT * FROM users WHERE id = '$id_user'");
         return view('karyawan.detail',['karyawan'=>$karyawan]);
    }

	function profile(Request $request) {
		$karyawan = \App\User::where('id',auth()->user()->id)->get();
		return view('karyawan.profile',[
			'karyawan' => $karyawan
		]);
	}

	public function deleteKaryawan(Request $request) {
        $id = (int) $request->id_delete;
        // Klaim tanpa pemilik membuat proses approval & laporan error.
        if ($id === (int) auth()->id() || DB::table('reimbursement')->where('id_user', $id)->exists() || DB::table('pengajuan')->where('id_user', $id)->exists()) {
            return response()->json(['message' => 'Karyawan ini masih punya data pengajuan/reimbursement sehingga tidak bisa dihapus.'], 422);
        }

        User::whereKey($id)->delete();
        return response()->json(['status' => 'success']);
    }

}
