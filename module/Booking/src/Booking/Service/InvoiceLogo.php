<?php
namespace Booking\Service;

use RuntimeException;

/**
 * Decode a bounded raster logo for embedding in PDF. No file paths or remote
 * resources are accepted; PNG transparency is kept as a PDF soft mask.
 */
class InvoiceLogo
{
    public static function decode(string $bytes): array
    {
        if (strlen($bytes) > 1048576 || strlen($bytes) < 16) throw new RuntimeException('Logo: maximal 1 MB.');
        $size=@getimagesizefromstring($bytes);
        if (!$size || $size[0]<1 || $size[1]<1 || $size[0]>1600 || $size[1]>1600 || $size[0]*$size[1]>1500000) {
            throw new RuntimeException('Logo: ungültige Datei oder zu große Bildabmessungen (max. 1600 Pixel je Seite, 1,5 Megapixel).');
        }
        if ($size[2]===IMAGETYPE_JPEG && in_array($size['channels']??0,[1,3],true) && ($size['bits']??0)===8 && substr($bytes,-2)==="\xff\xd9") {
            return ['width'=>$size[0],'height'=>$size[1],'space'=>$size['channels']===1?'DeviceGray':'DeviceRGB','filter'=>'DCTDecode','data'=>$bytes,'mask'=>null,'mime'=>'image/jpeg'];
        }
        if ($size[2]!==IMAGETYPE_PNG) throw new RuntimeException('Bitte ein PNG- oder JPEG-Logo verwenden.');
        return self::png($bytes,$size[0],$size[1]);
    }

    private static function png(string $bytes,int $width,int $height): array
    {
        $offset=8; $compressed=''; $palette=''; $transparency=''; $header=null; $end=false;
        while ($offset+12<=strlen($bytes)) {
            $length=unpack('N',substr($bytes,$offset,4))[1];
            if ($length>strlen($bytes)-$offset-12) break;
            $type=substr($bytes,$offset+4,4); $data=substr($bytes,$offset+8,$length);
            if (hash('crc32b',$type.$data,true)!==substr($bytes,$offset+8+$length,4)) throw new RuntimeException('Logo: beschädigte PNG-Datei.');
            $offset+=12+$length;
            if ($type==='IHDR' && $length===13) $header=unpack('Nwidth/Nheight/Cdepth/Ccolor/Ccompression/Cfilter/Cinterlace',$data);
            elseif($type==='PLTE') $palette=$data;
            elseif($type==='tRNS') $transparency=$data;
            elseif($type==='IDAT') $compressed.=$data;
            elseif($type==='IEND') { $end=true; break; }
        }
        if (!$end || !$header || $header['width']!==$width || $header['height']!==$height || $header['interlace'] || $header['compression'] || $header['filter']) throw new RuntimeException('Logo: bitte ein nicht verschachteltes Standard-PNG verwenden.');
        $type=$header['color']; $depth=$header['depth'];
        $channels=[0=>1,2=>3,3=>1,4=>2,6=>4][$type]??0;
        if (!$channels || !in_array($depth,[1,2,4,8],true) || ($depth!==8 && !in_array($type,[0,3],true))) throw new RuntimeException('Logo: bitte ein PNG mit maximal 8 Bit pro Kanal verwenden.');
        $stride=intdiv($width*$channels*$depth+7,8); $bpp=max(1,intdiv($channels*$depth+7,8));
        $expected=($stride+1)*$height;
        $raw=@gzuncompress($compressed,$expected);
        if ($raw===false || strlen($raw)!==$expected) throw new RuntimeException('Logo: beschädigte PNG-Bilddaten.');
        $previous=str_repeat("\0",$stride); $rgb=''; $alpha=''; $hasAlpha=false; $pos=0;
        for($y=0;$y<$height;$y++) {
            $filter=ord($raw[$pos++]); if($filter>4) throw new RuntimeException('Logo: ungültiger PNG-Filter.');
            $row='';
            for($i=0;$i<$stride;$i++) {
                $a=$i>=$bpp?ord($row[$i-$bpp]):0; $b=ord($previous[$i]); $c=$i>=$bpp?ord($previous[$i-$bpp]):0;
                $predict=match($filter){0=>0,1=>$a,2=>$b,3=>intdiv($a+$b,2),4=>self::paeth($a,$b,$c)};
                $row.=chr((ord($raw[$pos++])+$predict)&255);
            }
            for($x=0;$x<$width;$x++) {
                $opacity=255;
                if($type===0 || $type===3) {
                    $bit=$x*$depth;
                    $value=(ord($row[intdiv($bit,8)])>>(8-$depth-($bit%8)))&((1<<$depth)-1);
                    if($type===3) {
                        $index=$value*3;
                        if($index+3>strlen($palette)) throw new RuntimeException('Logo: fehlerhafte PNG-Palette.');
                        $rgb.=substr($palette,$index,3);
                        if(isset($transparency[$value])) $opacity=ord($transparency[$value]);
                    } else {
                        $gray=(int)round($value*255/((1<<$depth)-1)); $rgb.=str_repeat(chr($gray),3);
                        if(strlen($transparency)===2 && $value===unpack('n',$transparency)[1]) $opacity=0;
                    }
                } elseif($type===2 || $type===6) {
                    $i=$x*$channels; $rgb.=substr($row,$i,3);
                    if($type===6) $opacity=ord($row[$i+3]);
                    elseif(strlen($transparency)===6 && array_values(unpack('n3',$transparency))===[ord($row[$i]),ord($row[$i+1]),ord($row[$i+2])]) $opacity=0;
                } else {
                    $i=$x*2; $rgb.=str_repeat($row[$i],3); $opacity=ord($row[$i+1]);
                }
                $alpha.=chr($opacity); if($opacity!==255) $hasAlpha=true;
            }
            $previous=$row;
        }
        return ['width'=>$width,'height'=>$height,'space'=>'DeviceRGB','filter'=>'FlateDecode','data'=>gzcompress($rgb),'mask'=>$hasAlpha?gzcompress($alpha):null,'mime'=>'image/png'];
    }

    private static function paeth(int $a,int $b,int $c): int
    {
        $p=$a+$b-$c; $pa=abs($p-$a); $pb=abs($p-$b); $pc=abs($p-$c);
        return $pa<=$pb && $pa<=$pc?$a:($pb<=$pc?$b:$c);
    }
}
