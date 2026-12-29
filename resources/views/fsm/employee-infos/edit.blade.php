<!-- Last Modified Date: 18-04-2024
Developed By: Innovative Solution Pvt. Ltd. (ISPL)   -->
@extends('layouts.dashboard')
@section('title', $page_title)
@section('content')
@include('layouts.components.error-list')
@include('layouts.components.success-alert')
@include('layouts.components.error-alert')

<div class="card card-info">
	{!! Form::model($employeeInfos, ['method' => 'PATCH', 'action' => ['Fsm\EmployeeInfoController@update', $employeeInfos->id], 'class' => 'form-horizontal']) !!}
	@include('fsm/employee-infos.partial-form', ['submitButtomText' => 'Update'])
	{!! Form::close() !!}
</div>
<!-- /.card -->
@stop
