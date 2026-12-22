<?php
$url = 'https://api.github.com/repos/PHPMailer/PHPMailer/zipball/ebf1655bd5b99b3f97e1a3ec0a69e5f4cd7ea088';
$opts = stream_context_create([
    'http' => ['header' => "User-Agent: PHP\r\n"],
    'ssl' => ['verify_peer' => false, 'verify_peer_name' => false]
]);
$data = file_get_contents($url, false, $opts);
if ($data === false) {
    echo "DOWNLOAD_FAILED\n";
    exit(1);
}
file_put_contents('phpmailer.zip', $data);
