@extends('emails.layout')

@section('title', 'Xe đã sửa xong')
@section('subtitle', 'Phiếu sửa chữa '.$repairOrderCode)

@section('content')
    <p style="margin: 0 0 8px; font-size: 17px; font-weight: 700; color: #20252B;">Chào {{ $customerName }},</p>
    <p style="margin: 0 0 20px;">
        Xe {{ $vehicleName }} của quý khách đã sửa xong. Mời quý khách đến nhận xe lúc
        <strong style="color: #20252B;">{{ $pickupTime }} ngày {{ $pickupDate }}</strong>
        tại địa chỉ:
    </p>

    <p style="margin: 0 0 20px; padding: 14px 16px; border: 1px solid #E1E4E6; border-radius: 10px; font-weight: 700; color: #20252B;">
        {{ $garageAddress }}
    </p>

    <p style="margin: 0;">
        Vui lòng mang theo giấy tờ tùy thân. Nếu người nhận xe không phải chủ xe, vui lòng mang theo giấy ủy quyền hoặc giấy tờ liên quan.
    </p>
@endsection
