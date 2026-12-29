@extends('template.app')
@section('content')

<style type="text/css">
    .form-control{
        border-radius:5px;
    }
    .custom{
        height:2em; 
        width:80%;
        border-radius: 5px;
    }
    .dotted{
    border: dotted 2px #dee2e6;
    }
    .attachment-preview {
        display: inline-block;
        margin-right: 8px;
        margin-bottom: 8px;
        text-align: center;
        vertical-align: top;
        max-width: 120px;
    }
    .attachment-preview img {
        max-width: 90px;
        max-height: 90px;
        border: 1px solid #28a745;
        border-radius: 5px;
        display: block;
        margin-bottom: 4px;
        object-fit: cover;
    }
</style>
<script src="https://cdn.rawgit.com/igorescobar/jQuery-Mask-Plugin/1ef022ab/dist/jquery.mask.min.js"></script>

<div class="page-content">

  <div class="row">
    <div class="col-xl">
        <div class="card">
            <div class="card-body">
                <h5 class="card-title">RINCIAN REIMBURSEMENT</h5><hr>
                <p>Berikut merupakan data reimbursement yang diajukan oleh <b>{{$data->user->name}}</b>.</p><hr>
                @if(session()->has('success'))
                <div class="alert alert-success">
                    {{ session()->get('success') }}
                </div>
                @endif
                @if ($errors->any())
                    @foreach ($errors->all() as $error)
                        <div class="alert alert-danger">
                            {{ $error }}
                        </div>
                    @endforeach
                @endif
                <hr>
                @php
                    $approvalTimes = [1 => null, 2 => null, 3 => null];
                    if (\Illuminate\Support\Facades\Schema::hasTable('activity_logs')) {
                        $approvalLogs = \Illuminate\Support\Facades\DB::table('activity_logs')
                            ->where('module', 'reimbursement-medical')
                            ->where('action', 'approve')
                            ->where('subject_type', 'reimbursement')
                            ->where('subject_id', $data->id)
                            ->orderBy('created_at', 'asc')
                            ->get(['meta_json', 'created_at']);

                        foreach ($approvalLogs as $log) {
                            $meta = json_decode($log->meta_json ?? '', true);
                            $statusMeta = (int) ($meta['status'] ?? 0);
                            if (array_key_exists($statusMeta, $approvalTimes) && empty($approvalTimes[$statusMeta])) {
                                $approvalTimes[$statusMeta] = $log->created_at;
                            }
                        }
                    }
                    $formatApprovalTime = function ($statusCode) use ($approvalTimes) {
                        $raw = $approvalTimes[$statusCode] ?? null;
                        if (empty($raw)) {
                            return '-';
                        }
                        return date('d-m-Y H:i', strtotime((string) $raw));
                    };
                    $headerAttachments = collect();
                    if (\Illuminate\Support\Facades\Schema::hasTable('reimbursement_attachments')) {
                        $headerAttachments = \App\ReimbursementAttachment::where('reimbursement_id', $data->id)
                            ->where('module', 'medical')
                            ->where('detail_type', 'reimbursement_medical_header')
                            ->orderBy('id')
                            ->get();
                    }
                @endphp
                <table border="0">
                      <thead>
                          <tr>
                              <td width="400px"><span style="color:#66da90;"><h4>Rincian Reimbursement</h4></span></td>
                              <td width="60px">Tanggal : </td>
                              <td width="240px"><input type="text" class="form-control custom" readonly style="background-color: #ffffff;" value="{{$data->date}}"></td>
                              <td width="60px">Nomor : </td>
                              <td width="340px"><input type="text" class="form-control custom" readonly style="background-color: #ffffff;" value="{{$data->no_reimbursement}}"></td>
                              <td width="60px">Total : </td>
                              <td width="340px"><input type="text" class="form-control custom" readonly style="background-color: #ffffff;" value="{{number_format($data->nominal_pengajuan,0,',','.')}}"></td>
                          </tr>
                      </thead>
                  </table> 
                  <hr>
                  <div class="form-row">
                        <div class="form-group col-md-4">
                            <label for="inputEmail4">Mengetahui Head Department</label>
                            <input type="text" class="form-control" value="{{$data->mengetahui_op}}" readonly>
                            <small>Tanggal/Jam: {{ $formatApprovalTime(1) }}</small>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="inputPassword4">Mengetahui HR GA</label>
                            <input type="text" class="form-control" value="{{$data->mengetahui_finance}}" readonly >
                            <small>Tanggal/Jam: {{ $formatApprovalTime(2) }}</small>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="inputPassword4">Menyetujui Finance</label>
                            <input type="text" class="form-control" value="{{$data->mengetahui_owner}}" readonly >
                            <small>Tanggal/Jam: {{ $formatApprovalTime(3) }}</small>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="inputEmail4">Status</label>
                            @php
                                $status = "PENDING";
                                switch ($data->status) {
                                    case '1':
                                        $status = "APPROVED DIROPS";
                                        break;
                                    case '2':
                                        $status = "APPROVED FINANCE";
                                        break;
                                    case '3':
                                        $status = "APPROVED OWNER";
                                        break;
                                    case '9':
                                        $status = "REJECTED";
                                        break;
                                    case '5':
                                        $status = "SETTLED";
                                        break;
                                    
                                    default:
                                        # code...
                                        break;
                                }
                            @endphp
                            <input type="text" class="form-control" value="{{$status}}" readonly>
                        </div>
                        <div class="form-group col-md-12">
                            <button type="button" class="btn btn-info btn-sm" onclick="window.print()">Print</button>
                        </div>
                        @if ($data->status == 9)
                            
                        <div class="form-group col-md-4">
                            <label for="inputPassword4">Reject Reason</label>
                            <input type="text" class="form-control" value="{{$data->reject_reason}}" readonly >
                        </div>
                        @endif
                    </div>

                  <hr><span style="color:#66da90;"><h5>Rincian Reimbursement</h5></span><hr>
                  <table class="table table-bordered">
                        <thead>
                        <tr>
                            <td class="bg-secondary">Patient Name</td>
                            <td>{{$data->medicals[0]->patient_name}}</td>
                            <td class="bg-secondary">Diagnose</td>
                            <td>{{$data->medicals[0]->diagnose}}</td>
                            <td class="bg-secondary">Status</td>
                            <td>@switch($data->medicals[0]->status)
                                @case(1)
                                    Employee
                                @break
                                @case(2)
                                    Husband/Wife
                                @break
                                @case(3)
                                    Child
                                @break
                                @default
                                    
                            @endswitch</td>
                        </tr>
                        <tr>
                            <td class="bg-secondary">Department</td>
                            <td>{{$data->department}}</td>
                            <td class="bg-secondary">Diagnose</td>
                            <td>{{$data->remark}}</td>
                            <td class="bg-secondary">Attachment</td>
                            <td>
                                @if($headerAttachments->isNotEmpty())
                                    @foreach($headerAttachments as $attachment)
                                        @php
                                            $fileName = $attachment->file_name;
                                            $display = $attachment->original_name ?: $fileName;
                                        @endphp
                                        <div class="attachment-preview">
                                            <a href="{{ URL::to('/') }}/images/file_bukti/{{$fileName}}" target="_blank">
                                                <img src="{{ URL::to('/') }}/images/file_bukti/{{$fileName}}" alt="{{ $display }}">
                                            </a>
                                            <div style="font-size:10px;word-break:break-all;">{{ $display }}</div>
                                        </div>
                                    @endforeach
                                @elseif(!empty($data->file))
                                    <div class="attachment-preview">
                                        <a href="{{ URL::to('/') }}/images/file_bukti/{{$data->file}}" target="_blank">
                                            <img src="{{ URL::to('/') }}/images/file_bukti/{{$data->file}}" alt="{{ $data->file }}">
                                        </a>
                                        <div style="font-size:10px;word-break:break-all;">{{ $data->file }}</div>
                                    </div>
                                @else
                                    -
                                @endif
                            </td>
                        </tr>
                        </thead>
                        
                  </table>
                  <table class="table table-bordered">
                    <head>
                        <tr>
                            <th>No</th>
                            <th>Type</th>
                            <th>Name</th>
                            <th>Address</th>
                            <th>PIC</th>
                            <th>Phone</th>
                        </tr>
                    </head>
                    <?php $no=1;?>
                        @foreach($data->medicals as $row)
                        <tr>
                            <td width="1px">{{$no++}}</td>
                            <td>@switch($row->type)
                                @case(1)
                                    HOSPITAL
                                    @break
                                @case(2)
                                    CLINIC
                                    @break
                                @case(3)
                                    PHARMACY
                                    @break
                                @default
                                    {{$row->type}}
                                    
                            @endswitch</td>
                            <td>{{$row->name}}</td>
                            <td>{{$row->address}}</td>
                            <td>{{$row->pic}}</td>
                            <td>{{$row->phone}}</td>

                        </tr>
                        @endforeach
                  </table>
                  <table class="table table-bordered">
                    <head>
                        <tr>
                            <th>No</th>
                            <th>Name</th>
                            <th>Amount</th>
                        </tr>
                    </head>
                    <?php $no=1;?>
                        @foreach($data->medicalExpenses as $row)
                        <tr>
                            <td width="1px">{{$no++}}</td>
                            
                            <td>{{$row->name}}</td>
                            <td>{{number_format($row->amount,0,',','.')}}</td>

                        </tr>
                        @endforeach
                  </table>
                  
                        <hr><br>
                        <center>
                            @php
                                $isSuperadmin = in_array(auth()->user()->jabatan, ['superadmin', 'admin'], true);
                            @endphp
                            @if ($data->status == 0 && (auth()->user()->jabatan == 'Direktur Operasional' || $isSuperadmin) && ($isSuperadmin || (int) auth()->id() !== (int) $data->id_user))                                
                                <form action="{{url('/').'/reimbursement/approve/'.$data->id}}" method="POST">
                                    @csrf
                                    <input type="hidden" name="current_status" value="{{ $data->status }}">
                                    <a href="{!!url('reimbursement')!!}" class="btn btn-secondary">Kembali</a>&nbsp;&nbsp;
                                    <button type="submit" class="btn btn-primary" name="finish_button" id="finish_button">Setujui</button>
                                    <button type="button" class="btn btn-danger" data-toggle="modal" data-target="#modalReject" name="reject_button" id="reject_button">Reject</button>
                                </form>
                            @endif
                            
                            @if ($data->status == 1 && (in_array(auth()->user()->jabatan, ['Finance', 'HR GA']) || $isSuperadmin) && ($isSuperadmin || (int) auth()->id() !== (int) $data->id_user))                                
                                <form action="{{url('/').'/reimbursement/approve/'.$data->id}}" method="POST">
                                    @csrf
                                    <input type="hidden" name="current_status" value="{{ $data->status }}">
                                    <a href="{!!url('reimbursement')!!}" class="btn btn-secondary">Kembali</a>&nbsp;&nbsp;
                                    <button type="submit" class="btn btn-primary" name="finish_button" id="finish_button">Setujui</button>
                                    <button type="button" class="btn btn-danger" data-toggle="modal" data-target="#modalReject" name="reject_button" id="reject_button">Reject</button>
                                </form>
                            @endif
                            
                            @if ($data->status == 2 && (auth()->user()->jabatan == 'Owner' || $isSuperadmin) && ($isSuperadmin || (int) auth()->id() !== (int) $data->id_user))                                
                                <form action="{{url('/').'/reimbursement/approve/'.$data->id}}" method="POST">
                                    @csrf
                                    <input type="hidden" name="current_status" value="{{ $data->status }}">
                                    <a href="{!!url('reimbursement')!!}" class="btn btn-secondary">Kembali</a>&nbsp;&nbsp;
                                    <button type="submit" class="btn btn-primary" name="finish_button" id="finish_button">Setujui</button>
                                    <button type="button" class="btn btn-danger" data-toggle="modal" data-target="#modalReject" name="reject_button" id="reject_button">Reject</button>
                                </form>
                            @endif
                        @include('partials.rollback-approval')
                        </center>

            </div>
        </div>
    </div>
</div>


<!-- Modal Edit-->
<div class="modal fade" id="formModal" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="exampleModalLabel">Insert Pertanggungjawaban</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <i class="material-icons">close</i>
                </button>
            </div>
            <div id="detailPertanggungjawaban"></div>
              
        </div>
    </div>
</div>
<!-- End Modal Edit-->

<!-- Modal Change-->
<div class="modal fade" id="formModalChange" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="exampleModalLabel">Edit Pertanggungjawaban</h5>
                <!-- <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <i class="material-icons">close</i>
                </button> -->
            </div>
            <div id="changePertanggungjawaban"></div>
              
        </div>
    </div>
</div>
<!-- End Modal Change-->

<!-- Modal Change-->
<div class="modal fade" id="modalReject" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <form action="{{url('/reimbursement/reject/'.$data->id)}}" method="POST">
            @csrf
            <input type="hidden" name="current_status" value="{{ $data->status }}">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="exampleModalLabel">Reject Reason</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <i class="material-icons">close</i>
                    </button>
                </div>
                <div class="modal-body">
    
                    <div id="changePertanggungjawaban">
                        <div class="form-group">
                            <label for="">Reason</label>
                            <textarea name="reason" id="" cols="30" rows="10" class="form-control"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button class="btn btn-secondary" type="button" data-dismiss="modal" aria-label="Close">Back</button>
                    <button class="btn btn-primary" type="submit">Save</button>
                </div>
                  
            </div>
        </form>
    </div>
</div>
<!-- End Modal Change-->
  
@push('scripts')
<script type="text/javascript">
  $(document).ready(function(){
    $('[data-toggle="tooltip"]').tooltip();   
  });

  $( '.uang' ).mask('0.000.000.000.000.000', {reverse: true});

  $(document).on('click', '.edit', function(){
      var id = $(this).attr('id');
      console.log(id);
      $.ajax({
      url : '{{ route("getPertanggungjawaban") }}',
        type: 'POST',
        headers: {
        'X-CSRF-TOKEN': '{{ csrf_token() }}'
        },
        data:{id:id},
        success:function(data){
        $('#detailPertanggungjawaban').html(data)
        },
      });
  });

  $(document).on('click', '.change', function(){
      var id = $(this).attr('id');
      console.log(id);
      $.ajax({
      url : '{{ route("changePertanggungjawaban") }}',
        type: 'POST',
        headers: {
        'X-CSRF-TOKEN': '{{ csrf_token() }}'
        },
        data:{id:id},
        success:function(data){
        $('#changePertanggungjawaban').html(data)
        },
      });
  });

  $('select[name="metode"]').on('change', function(){
        var id = $(this).val();
        if(id) {
            $.ajax({
                url: '../getMetode/'+id,
                type:"GET",
                dataType:"json",
                beforeSend: function(){
                    $('.loader').css("visibility", "visible");
                },

                success:function(data) {

                    $('select[name="sumber"]').empty();

                    $.each(data, function(key, value){

                        $('select[name="sumber"]').append('<option value="'+ key +'">' + value + '</option>');

                    });
                },
                complete: function(){
                    $('.loader').css("visibility", "hidden");
                }
            });
        } else {
            $('select[name="sumber"]').empty();
        }

  });

  $('#form_finish').on('submit', function(event){
      event.preventDefault();
      $("#finish_button").prop("disabled", true);
      
      $.ajax({
           url:"../../pertanggungjawaban/finish",
           method:"POST",
           data:new FormData(this),
           contentType: false,
           cache: false,
           processData: false,
           dataType:"json",
           beforeSend: function(){
           $('.loader').css("visibility", "visible");
           $("#finish_button").prop("disabled", true);
           },
           success:function(data)
           {
           var html = '';
           if(data.errors)
           {
           alert('Data gagal disimpan!');
           }
           if(data.success)
           {
           alert('Data berhasil disimpan!');
           location.reload();
           }
           $('#form_result').html(html);
           $('#formModal').modal('hide');
           
           },
           complete: function(){
           $('.loader').css("visibility", "hidden");
           }
       });
        
    });



</script>
@endpush
@endsection
