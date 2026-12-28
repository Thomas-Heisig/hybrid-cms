<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/app/split-workshop-inbox.php';
function locationExpect(bool $actual, string $reason): void { if (!$actual) throw new RuntimeException($reason); }
locationExpect(splitWorkshopPhotoLocation(['latitude' => '53', 'longitude' => '8'], null, 1) === null, 'No consent');
$loc = splitWorkshopPhotoLocation(['location_consent' => '1', 'latitude' => '53.04', 'longitude' => '8.57', 'accuracy' => '12'], null, 1);
locationExpect($loc['browser'] === ['latitude' => 53.04, 'longitude' => 8.57, 'accuracy_m' => 12.0], 'Browser point');
$loc = splitWorkshopPhotoLocation(['location_consent' => '1', 'latitude' => 'NaN', 'longitude' => '180.1'], null, 1);
locationExpect(!isset($loc['browser']), 'Invalid coordinates');
locationExpect(splitWorkshopExifCoordinate(['53/1','2/1','24/1'], 'S', 'N','S',90) === -53.04, 'Signed EXIF DMS');
locationExpect(splitWorkshopExifCoordinate(['53/1','2/0','24/1'], 'N', 'N','S',90) === null, 'Zero denominator');
if (function_exists('exif_read_data')) {
    // Synthetic 1px image with an EXIF GPS IFD (no real personal location).
    $entry = static fn(int $tag, int $type, int $count, string $value): string => pack('vvV',$tag,$type,$count) . $value;
    $ifd = pack('v',1) . $entry(0x8825,4,1,pack('V',26)) . pack('V',0);
    $gps = pack('v',4) . $entry(1,2,2,"N\0\0\0") . $entry(2,5,3,pack('V',80))
        . $entry(3,2,2,"E\0\0\0") . $entry(4,5,3,pack('V',104)) . pack('V',0);
    $tiff = "II" . pack('vV',42,8) . $ifd . $gps . pack('V*',53,1,2,1,24,1,8,1,34,1,12,1);
    $app = "Exif\0\0" . $tiff;
    $image = imagecreatetruecolor(1,1); ob_start(); imagejpeg($image); $jpeg = ob_get_clean(); imagedestroy($image);
    $file = tempnam(sys_get_temp_dir(),'workshop-gps');
    try {
        file_put_contents($file,substr($jpeg,0,2)."\xff\xe1".pack('n',strlen($app)+2).$app.substr($jpeg,2));
        $fixture = ['path'=>$file,'mime'=>'image/jpeg'];
        locationExpect(splitWorkshopPhotoLocation([], $fixture, 1) === null, 'No EXIF without consent');
        $actual = splitWorkshopPhotoLocation(['location_consent'=>'1'], $fixture, 1);
        locationExpect($actual['exif'] === ['latitude'=>53.04,'longitude'=>8.57], 'GPS extracted');
    } finally { unlink($file); }
}
echo "Workshop location tests passed.\n";