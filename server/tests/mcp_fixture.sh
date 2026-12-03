T=/tmp/mcpt; R=$(cd "$(dirname "$0")/../.." && pwd)
rm -rf $T; mkdir -p $T/home/public_html/api $T/home/public_html/testtag_uploads $T/outside
echo '<?php $db="secret";' > $T/home/public_html/api/config.php; echo "PHP Warning: x on line 1" > $T/home/public_html/api/error_log
echo '<h1>Home</h1>' > $T/home/public_html/index.html; echo 'photo' > $T/home/public_html/testtag_uploads/a.jpg
echo 'outside secret' > $T/outside/s.txt; ln -s $T/outside $T/home/public_html/escape; printf '\x89PNG\x00\x01binary' > $T/home/public_html/logo.png
cp $R/server/api/mcp.php $T/home/public_html/api/
(cd $T/home/public_html && setsid env ZS_MCP_SITE_ROOT=$T/home/public_html ZS_MCP_STATE_DIR=$T/home/zs-mcp php -S 127.0.0.1:8790 -t $T/home/public_html >/tmp/mcpt.log 2>&1 &)
sleep 1; curl -s -o /dev/null -w "setup %{http_code}\n" http://127.0.0.1:8790/api/mcp.php
