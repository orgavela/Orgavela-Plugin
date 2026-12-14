<?php
// Standalone release regression; deliberately does not require dev dependencies.
if (PHP_SAPI !== 'cli') exit(1);
$root=dirname(__DIR__);
$zip=new ZipArchive();
if ($zip->open($root.'/dist/uop-core.zip')!==true) throw new RuntimeException('Release ZIP missing');
// Every file in the package must be named here. A new kind of file, at whatever
// depth, fails the check until it is allowed on purpose (evaluation finding F1-15).
$allowed=[
    '~^uop-core/(uop-core\.php|uninstall\.php|readme\.txt|LICENSE|THIRD-PARTY-NOTICES\.md)$~',
    // Translations: one file per language, in the form WordPress reads without a detour.
    '~^uop-core/languages/uop-core-[a-z]{2,3}(?:_[A-Z]{2})?(?:_[a-z]+)?\.l10n\.php$~',
    '~^uop-core/src/(?:[A-Za-z0-9]+/)*[A-Za-z0-9]+\.php$~',
    '~^uop-core/schema/manifest\.json$~',
    '~^uop-core/build/manifest\.json$~',
    '~^uop-core/vendor/autoload\.php$~',
    '~^uop-core/vendor/composer/(?:[A-Za-z0-9_]+\.php|installed\.json|LICENSE)$~',
    '~^uop-core/vendor/woocommerce/action-scheduler/(?:action-scheduler\.php|functions\.php|license\.txt|readme\.txt|changelog\.txt|README\.md)$~',
    '~^uop-core/vendor/woocommerce/action-scheduler/(?:classes|deprecated|lib)/(?:[A-Za-z0-9_-]+/)*(?:[A-Za-z0-9_.-]+\.php|LICENSE|README\.md)$~',
];
$names=[];
for($i=0;$i<$zip->numFiles;$i++) {
    $name=$zip->getNameIndex($i);
    $names[]=$name;
    foreach(explode('/',$name) as $segment) {
        if ($segment===''||$segment[0]==='.'||in_array($segment,['bin','tests','test','docs','node_modules'],true)) throw new RuntimeException('Development file in ZIP: '.$name);
    }
    $known=false;
    foreach($allowed as $pattern) { if (preg_match($pattern,$name)===1) { $known=true; break; } }
    if (!$known) throw new RuntimeException('Unexpected file in ZIP: '.$name);
}
foreach(['uop-core/uop-core.php','uop-core/uninstall.php','uop-core/languages/uop-core-de_DE.l10n.php','uop-core/readme.txt','uop-core/LICENSE','uop-core/THIRD-PARTY-NOTICES.md','uop-core/schema/manifest.json','uop-core/build/manifest.json','uop-core/vendor/autoload.php','uop-core/vendor/composer/installed.json','uop-core/vendor/woocommerce/action-scheduler/action-scheduler.php','uop-core/vendor/woocommerce/action-scheduler/license.txt','uop-core/src/Core/Bootstrap.php'] as $required) {
    if (!in_array($required,$names,true)) throw new RuntimeException('Required file missing from ZIP: '.$required);
}
$sources=[];
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/src',FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->isFile()) $sources[]='uop-core/'.str_replace('\\','/',substr($file->getPathname(),strlen($root)+1));
}
$packaged=array_values(array_filter($names,static fn(string $name):bool=>str_starts_with($name,'uop-core/src/')));
sort($sources,SORT_STRING); sort($packaged,SORT_STRING);
if ($sources!==$packaged) throw new RuntimeException('Packaged source files differ from src/');
foreach(['uninstall.php','languages/uop-core-de_DE.l10n.php'] as $same) {
    if ($zip->getFromName('uop-core/'.$same)!==file_get_contents($root.'/'.$same)) throw new RuntimeException('Packaged file differs from the repository: '.$same);
}
$version=json_decode(file_get_contents($root.'/package.json'),true,512,JSON_THROW_ON_ERROR)['version'];
if (!str_contains($zip->getFromName('uop-core/uop-core.php'),' * Version: '.$version."\n")) throw new RuntimeException('Wrong release version');
if (!str_contains($zip->getFromName('uop-core/uop-core.php'),"define( 'UOP_CORE_VERSION', '".$version."' );")) throw new RuntimeException('Wrong version constant');
if ($zip->getFromName('uop-core/schema/manifest.json')!==file_get_contents($root.'/schema/manifest.json')) throw new RuntimeException('Packaged schema changed');
$zip->close();
$directory=sys_get_temp_dir().'/uop-http-'.bin2hex(random_bytes(8));
mkdir($directory);
copy($root.'/bin/package.php',$directory.'/package.php');
$socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
if (!$socket) throw new RuntimeException($error);
$address=stream_socket_get_name($socket,false); fclose($socket);
$server=proc_open([PHP_BINARY,'-S',$address,'-t',$directory],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
if (!is_resource($server)) throw new RuntimeException('Test HTTP server failed');
try {
    $context=stream_context_create(['http'=>['ignore_errors'=>true,'timeout'=>1]]);
    $deadline=microtime(true)+10;
    do {
        $http_response_header=[];
        $body=@file_get_contents('http://'.$address.'/package.php',false,$context);
        if ($body!==false) break;
        usleep(50000);
    } while(microtime(true)<$deadline);
    if (!str_contains($http_response_header[0]??'','403') || $body!=='') throw new RuntimeException('Packaging script did not reject HTTP before loading dependencies');
    if (array_values(array_diff(scandir($directory),['.','..','package.php']))!==[]) throw new RuntimeException('HTTP request wrote files');
    echo "PASS: ZIP holds only allowed runtime files (".count($names)."); source packaging endpoint returns 403 without side effects.\n";
} finally {
    proc_terminate($server); foreach($pipes as $pipe)fclose($pipe); proc_close($server);
    unlink($directory.'/package.php'); rmdir($directory);
}
