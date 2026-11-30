#!/bin/sh
# MeData - skrip menjalankan server untuk pengembangan.
#
# Skrip ini melakukan dua hal:
#   1. Menaikkan batas unggah PHP agar impor Excel sampai 10 MB diterima Laravel.
#   2. Menyalakan server bawaan Laravel pada 0.0.0.0:8000.
#
# php.ini sistem tidak diubah; berkas konfigurasi ditulis di direktori
# sementara lalu dibaca lewat PHP_INI_SCAN_DIR.

set -e

# Siapkan direktori sementara untuk berkas .ini tambahan.
mkdir -p /tmp/opencode
PHP_INI_DIR="$(mktemp -d /tmp/opencode/medata-php-ini.XXXXXX)"
trap 'rm -rf "$PHP_INI_DIR"' EXIT INT TERM

cat > "$PHP_INI_DIR/uploads.ini" <<'INI'
upload_max_filesize = 12M
post_max_size = 16M
INI

# Direktori scan bawaan WAJIB tetap ikut. Bila diganti seluruhnya dengan
# direktori sementara, PHP kehilangan konfigurasi ekstensi dan Laravel gagal
# boot dengan "Target class [config] does not exist".
DEFAULT_INI_DIR="$(/usr/bin/php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;')"
if [ -n "${PHP_INI_SCAN_DIR:-}" ]; then
    export PHP_INI_SCAN_DIR="$PHP_INI_SCAN_DIR:$PHP_INI_DIR"
else
    export PHP_INI_SCAN_DIR="$DEFAULT_INI_DIR:$PHP_INI_DIR"
fi

/usr/bin/php artisan serve --host=0.0.0.0 --port=8000
