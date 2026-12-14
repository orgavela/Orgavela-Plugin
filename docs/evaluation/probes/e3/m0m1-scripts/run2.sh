#!/bin/sh
W="wp --allow-root --path=/wp"
echo "== R1 six real parallel runner processes on a fresh database"
target=$(php -r 'echo microtime(true) + 8;')
for i in 1 2 3 4 5 6; do ( $W eval-file tests/probe/parallel.php "$target" 2>&1 | grep RESULT | sed "s/^/proc$i /" ) & done
wait
echo "== R2 state + real deadlock"
$W eval-file tests/probe/deadlock.php 2>&1 | grep -E "^(OPTIONS|STATE|DEADLOCK|Fatal|Error|PHP Fatal)" 
echo "== END"
