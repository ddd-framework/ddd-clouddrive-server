#!/bin/bash
# Roles of the image (docs/operations.md › Roles):
#   php-fpm  PHP-FPM in the foreground (the web pod's container `php`; it dies when FPM dies)
#   nginx    nginx in the foreground (the web pod's container `nginx`, FastCGI to 127.0.0.1:9000 in the same pod)
#   web      both in one container for a local run: the container exits as soon as either process exits
# Anything else runs as a command of the image, e.g. `php app/bin/console messenger:consume drive_ingest`.
# /healthz is answered by PHP (DriveProbesController) through nginx: a pod whose FPM is gone fails its liveness probe.
set -euo pipefail
# the web gateway's slot file (docs/operations.md › Web gateway): before FPM starts, the spool (upload_tmp_dir, a
# volume that outlives a crashed container) is emptied and checked, then a fresh file of free slots is written; a
# spool that cannot be emptied stops the start (set -e). pm.max_children 16 of the main pool − 2 kept for the probes
# (docker/nginx.conf passes the same values)
init_gateway_slots() {
    php /srv/clouddrive/app/gateway/admit.php --init /tmp/clouddrive-gateway/slots 14 /var/lib/clouddrive/spool
    # the preview lane (64 reads admitted at once, served by the pool `preview`): a slot file of its own
    php /srv/clouddrive/app/gateway/admit.php --init /tmp/clouddrive-gateway/preview-slots 64 /var/lib/clouddrive/spool
}
case "${1:-web}" in
    php-fpm)
        init_gateway_slots
        exec php-fpm --nodaemonize
        ;;
    nginx)
        exec nginx -g 'daemon off;'
        ;;
    web)
        # a stop (TERM from a runtime, QUIT as the image's STOPSIGNAL) reaches both as the graceful QUIT
        trap 'kill -QUIT $(jobs -p) 2>/dev/null' TERM QUIT
        init_gateway_slots
        php-fpm --nodaemonize &
        nginx -g 'daemon off;' &
        # the first process to exit ends the container (its status), the other is stopped
        set +e
        wait -n
        status=$?
        kill -QUIT $(jobs -p) 2>/dev/null
        wait
        exit "$status"
        ;;
    *)
        exec "$@"
        ;;
esac
