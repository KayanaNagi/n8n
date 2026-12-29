# NakaStudio Photo Booth

## Menjalankan di XAMPP

1. Letakkan folder ini di `C:\xampp\htdocs\Tugas 7 DIP`.
2. Nyalakan **Apache** dan **MySQL** dari XAMPP Control Panel.
3. Buka `http://localhost/Tugas%207%20DIP/` untuk masuk ke halaman beranda.
4. Klik **Mulai foto** di beranda, buat transaksi QRIS demo, lalu konfirmasi simulasi. Kode QR yang ditampilkan hanya ilustrasi, tidak dapat dipindai, dan tidak menerima uang.
5. Setelah konfirmasi, pilih jumlah foto di beranda dan lanjut ke studio foto. Setelah semua jepretan selesai, aplikasi membuka halaman editor foto.
6. Di editor foto, pilih setiap foto untuk menambahkan filter atau menghapus dan mengganti background. Thumbnail ikut menampilkan hasil edit. Untuk mengulang jepretan, pilih **Kembali ambil foto**, lalu pilih slot foto yang ingin diulang.
7. Pilih **Simpan edit & lanjut ke strip** untuk menyimpan semua editan dan membuka editor strip. Pilih Classic, Pastel, Film, Minimal, Retro, atau Midnight, lalu simpan dan unduh hasilnya. Klik **Selesai & kembali ke beranda** untuk kembali ke halaman utama.

Saat transaksi demo dibuat, `api.php` otomatis membuat tabel `photobooth_sessions` serta `photobooth_photos` di database yang sudah dikonfigurasi. Database `snapstudio` lama tidak dihapus atau dimigrasikan; data lama tetap tersimpan di sana.

Foto tiap jepretan dan hasil strip disimpan di folder `uploads/`, sedangkan status transaksi demo, pilihan desain, jumlah foto, dan lokasi file dicatat di database. PHP memerlukan ekstensi PDO MySQL dan dukungan pembacaan gambar.
Secara bawaan API memakai MySQL lokal XAMPP (`127.0.0.1`, database `NakaStudio`, user `root`, tanpa password). Untuk hosting InfinityFree:

1. Gunakan database yang sudah ada di InfinityFree: `if0_43429793_nakastudio`. Tabel `photobooth_sessions` dan `photobooth_photos` pada database tersebut sudah sesuai dengan skema aplikasi.
2. Salin `database.config.example.php` menjadi `database.config.php`.
3. Pastikan `host`, `database`, dan `username` sesuai nilai di Control Panel InfinityFree, lalu isi `password` dengan password database dari panel. Jangan membuat database baru dengan nama `NakaStudio` di hosting.
4. Upload file `database.config.php` bersama aplikasi. Akses web langsung ke file konfigurasi diblokir oleh `.htaccess`.

Jangan gunakan alamat database InfinityFree dari XAMPP lokal: koneksi database jarak jauh dari komputer biasanya tidak diizinkan. Jalankan aplikasi di hosting InfinityFree agar PHP tersambung dari server hosting. Environment variable `PHOTOBOOTH_DB_HOST`, `PHOTOBOOTH_DB_NAME`, `PHOTOBOOTH_DB_USER`, dan `PHOTOBOOTH_DB_PASS` tetap didukung dan akan mengesampingkan nilai di file konfigurasi lokal.

Untuk pengiriman data sesi ke Google Sheets setelah strip disimpan, Production URL webhook n8n disimpan di konfigurasi server-side `api.php` pada `$n8nSheetsWebhookUrl`. Aktivasi workflow (Publish) diperlukan agar URL `/webhook/photobooth-transaksi` berjalan secara otomatis. Jangan gunakan URL `/webhook-test/` untuk hosting publik, karena URL tersebut hanya aktif saat webhook sedang didengarkan untuk pengujian. Di workflow, petakan Webhook ke Google Sheets **Append or Update Row** dengan `session_code` sebagai kolom pencocokan. Payload menggunakan `session_code` (nilai dari `order_code`), `payment_status`, `payment_method`, `amount`, `strip_desain` (nilai dari `strip_design`), `photo_count`, `strip_path`, `created_at`, dan `paid_at`. Atur Webhook agar merespons setelah node terakhir selesai, bukan `Immediately`, agar kegagalan Google Sheets terlihat oleh aplikasi. Jika sinkronisasi gagal, strip tetap tersimpan dan halaman editor menampilkan peringatan.
URL webhook dapat ditimpa melalui environment Apache `PHOTOBOOTH_N8N_SHEETS_WEBHOOK_URL` dan `PHOTOBOOTH_N8N_EMAIL_WEBHOOK_URL` tanpa mengubah kode.
Untuk hosting publik, atur `PHOTOBOOTH_PUBLIC_BASE_URL` ke alamat dasar aplikasi, misalnya `https://domainmu.com/Tugas-Photobooth`. Variabel ini dipakai untuk membuat `strip_url`; lampiran Gmail tetap dikirim melalui `imageBase64`.

Setelah strip disimpan, pengguna dapat memasukkan email. Aplikasi mengirim `email`, `strip_url`, `fileName`, `mimeType`, dan `imageBase64` ke webhook khusus `$n8nEmailWebhookUrl`, sedangkan sinkronisasi Google Sheets menggunakan `$n8nSheetsWebhookUrl`. Kedua workflow n8n harus dipublish pada masing-masing Production URL. Tambahkan kondisi di jalur Gmail agar node Gmail hanya berjalan jika `email` tidak kosong. Di n8n, field webhook tersedia di dalam `body`. Untuk lampiran, tambahkan node **Extract From File** atau node Code yang mengubah `body.imageBase64` menjadi binary, lalu gunakan nama binary yang sama pada field **Attachment** node Gmail.

Jika kamera menampilkan pesan sedang digunakan, tutup aplikasi lain (misalnya aplikasi Camera, Zoom, atau Meet) dan tab browser lain yang sedang memakai kamera. Pastikan izin kamera untuk `localhost` diaktifkan dari ikon di bilah alamat, lalu coba lagi. Saat halaman ditutup atau berpindah ke editor, stream kamera dilepas otomatis. Fitur hapus background tersedia setelah foto selesai diambil pada halaman editor foto dan memerlukan internet untuk memuat model.
