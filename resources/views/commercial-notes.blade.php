@if($specific !== '' || !empty($custom['mention']) || !empty($custom['merci']))
<div style="margin-top:5pt;font-size:8pt;line-height:1.25;word-wrap:break-word;page-break-inside:avoid">
@if($specific !== '')<div>{{ $specific }}</div>@endif
@if(!empty($custom['mention']))<div style="color:#42596b">{{ $custom['mention'] }}</div>@endif
@if(!empty($custom['merci']))<div style="font-weight:bold;margin-top:3pt">{{ $custom['merci'] }}</div>@endif
</div>
@endif
