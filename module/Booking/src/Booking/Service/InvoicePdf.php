<?php
namespace Booking\Service;

class InvoicePdf
{
    public static function render(array $invoice, array $items): string
    {
        $snapshot=json_decode($invoice['snapshot'],true,512,JSON_THROW_ON_ERROR);
        $issuer=$snapshot['issuer']; $recipient=$snapshot['recipient'];
        $money=fn($c)=>BillingService::money((int)$c).' '.$invoice['currency'];
        $lines=array_merge(!empty($invoice['preview'])?['VORSCHAU - KEINE RECHNUNG','Keine Rechnungsnummer vergeben.','']:[],[$issuer['name'], $issuer['address'], 'UID: '.$issuer['vat_id'], $issuer['email'], '',
            'Rechnung '.BillingService::number($invoice), (!empty($invoice['preview'])?'Vorschau erstellt: ':'Ausgestellt: ').substr($invoice['issued_at'],0,10),
            'Leistungszeitraum: '.substr($invoice['period'],0,7), '',
            $recipient['name'], $recipient['address'], '', 'Leistungen:']);
        foreach ($invoice['warnings']??[] as $warning) $lines[]='Hinweis: '.$warning;
        $taxGroups=[];
        foreach ($items as $item) {
            $lines[]=$item['service_date'].'  '.$item['description'];
            $lines[]='  Netto '.$money($item['net_cents']).' | USt '.$item['vat_rate'].'% '.$money($item['tax_cents']).' | Brutto '.$money($item['total_cents']);
            $rate=$item['vat_rate'];
            $taxGroups[$rate]=($taxGroups[$rate]??0)+(int)$item['tax_cents'];
        }
        $lines[]=''; $lines[]='Netto: '.$money($invoice['net_cents']);
        foreach ($taxGroups as $rate=>$tax) $lines[]='USt '.$rate.'%: '.$money($tax);
        $lines[]='Gesamt: '.$money($invoice['total_cents']); $lines[]=$issuer['tax_note']??''; $lines[]=$issuer['payment'];
        $wrapped=[];
        foreach ($lines as $line) foreach (explode("\n",wordwrap(iconv('UTF-8','Windows-1252//TRANSLIT',str_replace("\r",'',(string)$line)),85,"\n",true)) as $part) $wrapped[]=$part;
        $logo=null;
        if (!empty($snapshot['logo'])) {
            $bytes=base64_decode($snapshot['logo'],true);
            if ($bytes===false) throw new \RuntimeException('Ungültiges gespeichertes Rechnungslogo.');
            $logo=InvoiceLogo::decode($bytes);
        }
        $pages=array_chunk($wrapped,$logo?42:48); $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'];
        $firstPageId=4;
        $imageResource='';
        if ($logo) {
            $imageId=4;
            $maskId=$logo['mask']!==null?5:null;
            $maskRef=$maskId?' /SMask '.$maskId.' 0 R':'';
            $objects[$imageId]="<< /Type /XObject /Subtype /Image /Width ".$logo['width']." /Height ".$logo['height']." /ColorSpace /".$logo['space']." /BitsPerComponent 8 /Filter /".$logo['filter'].$maskRef." /Length ".strlen($logo['data'])." >>\nstream\n".$logo['data']."\nendstream";
            if ($maskId) {
                $objects[$maskId]="<< /Type /XObject /Subtype /Image /Width ".$logo['width']." /Height ".$logo['height']." /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length ".strlen($logo['mask'])." >>\nstream\n".$logo['mask']."\nendstream";
            }
            $firstPageId=$maskId?6:5;
            $imageResource=' /XObject << /Logo 4 0 R >>';
        }
        $kids=[];
        foreach ($pages as $index=>$page) {
            $p=$firstPageId+$index*2; $c=$p+1; $kids[]="$p 0 R";
            $stream='';
            if ($logo) {
                $scale=min(145/$logo['width'],60/$logo['height']);
                $width=$logo['width']*$scale; $height=$logo['height']*$scale;
                $stream=sprintf("q %.3F 0 0 %.3F %.3F %.3F cm /Logo Do Q\n",$width,$height,545-$width,800-$height);
            }
            $stream.="BT /F1 10 Tf 50 ".($logo?720:790)." Td 15 TL\n";
            foreach ($page as $line) {
                $line=str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$line);
                $stream.="($line) Tj T*\n";
            }
            $stream.="ET\n";
            $objects[$p]="<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >>$imageResource >> /Contents $c 0 R >>";
            $objects[$c]="<< /Length ".strlen($stream)." >>\nstream\n".$stream."endstream";
        }
        $objects[2]='<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ',$kids).'] >>';
        ksort($objects); $pdf="%PDF-1.4\n"; $offsets=[0];
        foreach ($objects as $id=>$object) { $offsets[$id]=strlen($pdf); $pdf.="$id 0 obj\n$object\nendobj\n"; }
        $xref=strlen($pdf); $pdf.="xref\n0 ".count($offsets)."\n0000000000 65535 f \n";
        for($i=1;$i<count($offsets);$i++) $pdf.=sprintf("%010d 00000 n \n",$offsets[$i]);
        return $pdf."trailer\n<< /Size ".count($offsets)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
