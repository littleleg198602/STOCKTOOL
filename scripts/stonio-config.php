<?php
// Run only with PHP CLI on a trusted machine; upload generated config.php outside public www.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(file_exists('stonio-config.php')){fwrite(STDERR,"stonio-config.php already exists\n");exit(1);}
$password=bin2hex(random_bytes(16));$token=bin2hex(random_bytes(32));
$config=['password_hash'=>password_hash($password,PASSWORD_DEFAULT),'worker_token'=>$token];
umask(0077);
file_put_contents('stonio-config.php',"<?php\nreturn ".var_export($config,true).";\n");
echo "STONIO password: $password\nWorker token: $token\nUpload stonio-config.php as stocktool-private/stonio/config.php (outside www).\n";