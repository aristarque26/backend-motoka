<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Billet de voyage · Motoka</title>
<style>
@page { margin: 14pt; }
body { margin:0; font:9pt "DejaVu Sans",sans-serif; color:#12243b; }
table { width:100%; table-layout:fixed; border-collapse:collapse; }
td { vertical-align:middle; padding:3.5pt 8pt; word-wrap:break-word; }
.brand { background:{{ $color }}; color:{{ $ink }}; }
.brand td { padding:7pt; }
.label { font-size:7.5pt; color:#526782; letter-spacing:.45pt; margin-bottom:3pt; }
.strong { font-size:12pt; font-weight:bold; }
.right { text-align:right; }
.route { background:#edf4fa; border-top:4pt solid {{ $color }}; }
.city { font-size:13pt; font-weight:bold; }
.box { border:1pt solid #cfdae6; }
.seat { color:{{ $ink }}; text-align:center; background:{{ $color }}; }
.seat b { font-size:18pt; }
.line { border-bottom:1pt solid #dae4ed; }
.stub { border-top:1.4pt dashed #94acc1; }
.small { font-size:8pt; color:#526782; line-height:1.4; }
@if($compactTicket)
@page {margin:10pt}
body {font-size:8pt}
td,.brand td {padding:2pt 6pt}
.city,.strong {font-size:10pt}
.small,.label {font-size:7pt;line-height:1.15}
@endif
</style>
</head>
<body>
<div class="box">
<table class="brand"><tr>
@if($logo)<td style="width:42pt"><img style="max-width:42pt;max-height:34pt" src="data:image/png;base64,{{ base64_encode(file_get_contents($logo)) }}"></td>@endif
<td><b>{{ $company }}</b><br><span style="font-size:8pt">BILLET DE VOYAGE</span>@if(!empty($custom['entete']))<br><span style="font-size:7.5pt">{{ $custom['entete'] }}</span>@endif</td>
<td class="right" style="width:95pt"><b>{{ $specimen ? 'SPÉCIMEN' : 'MOTOKA' }}</b><br>Course #{{ $tripId }}</td>
</tr></table>
<table class="route"><tr>
<td><div class="label">DÉPART</div><div class="city">{{ $from }}</div>{{ $departure }}</td>
<td class="right"><div class="label">ARRIVÉE PRÉVUE</div><div class="city">{{ $to }}</div>{{ $arrival }}</td>
</tr></table>
<table><tr class="line">
<td><div class="label">VOYAGEUR</div><div class="strong">{{ $name }}</div></td>
<td class="seat" style="width:65pt">SIÈGE<br><b>{{ $seat }}</b></td>
</tr></table>
<table>
<tr class="line"><td><div class="label">POINT DE DÉPART</div>{{ $stop }}</td>
<td class="right"><div class="label">VÉHICULE</div>{{ $plate }}</td></tr>
<tr><td><div class="label">TARIF INDIVIDUEL</div><b>{{ $price }}</b></td>
<td class="right"><div class="label">PAYÉ POUR CE SIÈGE</div><b>{{ $paid }}</b></td></tr>
<tr><td colspan="2"><b>{{ $payment }}</b>
@if($groupTotal)<div class="small">Réservation complète · Total {{ $groupTotal }} · Payé {{ $groupPaid }}</div>@endif
</td></tr>
</table>
<table class="stub"><tr>
<td style="width:119pt;text-align:center">
@if($image)<img width="152" height="152" src="{{ $image }}">@elseif($specimen)<div style="border:1pt dashed #526782;padding:45pt 0;font-size:8pt">SPÉCIMEN<br>SANS VALEUR</div>@else<b>ARCHIVE</b>@endif
</td>
<td><div class="label">RÉSERVATION #{{ $bookingId }}</div><b>{{ $status }}</b>
<p style="font-size:8pt">{{ $reference }}</p>
<div class="small">{{ $image ? 'Présentez ce code à l’embarquement. Il est valable pour une seule personne.' : 'Ce document ne permet plus d’embarquer.' }}</div></td>
</tr></table>
</div>
<div class="small" style="word-wrap:break-word;margin-top:5pt">{{ $contact }}<br>Horaires de Lubumbashi · Ce billet ne remplace pas un reçu.</div>
@include('commercial-notes')
@if(!empty($custom['pied']))<div class="small" style="word-wrap:break-word;border-top:1pt solid #d9e1ec;margin-top:4pt">{{ $custom['pied'] }}</div>@endif
</body>
</html>