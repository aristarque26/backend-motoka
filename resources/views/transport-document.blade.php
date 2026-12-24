<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><style>
@page {margin:42pt 40pt {{ !empty($custom['pied']) ? 70 : 52 }}pt}
body{font-family:"DejaVu Sans",sans-serif;color:#183345;font-size:10pt;line-height:1.45}
.brand{border-bottom:4px solid {{ $color }};padding-bottom:16pt;min-height:47pt}
.brand strong{font-size:16pt} .contact,footer{color:#526B78;font-size:8pt}
.logo{float:right;max-width:115pt;max-height:45pt}
h1{font-size:22pt;line-height:1.2;margin:24pt 0 5pt} .subtitle{color:#416579;margin-bottom:18pt}
table{border-collapse:collapse;width:100%;table-layout:fixed}
th,td{padding:8pt 6pt;text-align:left;word-wrap:break-word}
th{background:{{ $commercialDocument ? $color : '#13485D' }};color:{{ $commercialDocument ? $ink : 'white' }};font-size:9pt}
tr:nth-child(even) td{background:#EFF5F6} td{border-bottom:1px solid #DDE8EB}
thead{display:table-header-group} tr,.code{page-break-inside:avoid}
.code{text-align:center;font-weight:bold;letter-spacing:1pt;margin:14pt 0}
.note{background:#EFF5F6;border-left:3pt solid {{ $color }};padding:9pt;margin-top:12pt}
footer{position:fixed;bottom:-{{ !empty($custom['pied']) ? 46 : 28 }}pt;width:100%;border-top:1px solid #CAD9DE;padding-top:5pt}
.page:after{content:counter(page)} .page{float:right}
</style></head><body>
<footer><span class="page">Page </span>@if(!empty($custom['pied'])){{ $custom['pied'] }}<br>@endif{{ $stamp }}</footer>
@if($specimen)<div style="text-align:center;font-weight:bold;color:#932316">SPÉCIMEN · SANS VALEUR</div>@endif
<div class="brand">
@if($logo)<img class="logo" src="data:image/png;base64,{{ base64_encode(file_get_contents($logo)) }}">@endif
<strong>{{ $company }}</strong>@if(!empty($custom['entete']))<div style="word-wrap:break-word">{{ $custom['entete'] }}</div>@endif<div class="contact" style="word-wrap:break-word">{{ $contact }}</div>
</div>
<h1>{{ $title }}</h1><div class="subtitle">{{ $subtitle }}</div>
<table><thead><tr>@foreach($headers as $heading)<th>{{ $heading }}</th>@endforeach</tr></thead>
<tbody>@foreach($rows as $row)<tr>@foreach($row as $i=>$value)
<td>{{ $i && (is_int($value) || is_float($value)) ? number_format($value,2,',',' ') : $value }}</td>
@endforeach</tr>@endforeach</tbody></table>
@if($image)<div class="code"><img src="{{ $image }}" width="164" height="164"><br>{{ $qr }}</div>@endif
@foreach($notes as $note)<div class="note">{{ $note }}</div>@endforeach
@include('commercial-notes')
</body></html>