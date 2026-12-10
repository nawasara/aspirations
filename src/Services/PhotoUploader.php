<?php

namespace Nawasara\Aspirations\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Nawasara\Aspirations\Exceptions\SubmissionException;
use Nawasara\Aspirations\Models\Attachment;
use Nawasara\Aspirations\Models\Report;
use Nawasara\Aspirations\Models\Response;
use Nawasara\Aspirations\Support\ImageSanitizer;
use Nawasara\Aspirations\Support\Settings;
use Nawasara\Vault\Services\MinioDisk;

/**
 * Unggah foto laporan & bukti tindak lanjut ke MinIO.
 *
 * Aturan foto ASIMETRIS dengan sengaja (D2):
 *
 *   foto WARGA   → wajib dari kamera (#21). Warga memang sedang di lokasi saat
 *                  melapor, dan itulah yang membuat titik GPS-nya bermakna.
 *   foto BUKTI   → kamera ATAU galeri. Petugas bisa memotret saat sinyal mati
 *                  lalu mengunggah dari kantor, atau memakai kamera dinas.
 *                  Memaksa kamera aplikasi akan menghukum petugas yang bekerja
 *                  jujur di daerah bersinyal buruk.
 *
 * Untuk foto bukti, EXIF DICATAT tetapi tidak pernah memblokir — penandanya
 * untuk mata Kabid saat memverifikasi.
 */
class PhotoUploader
{
    /**
     * Simpan satu foto laporan warga.
     *
     * @param  string  $source  'camera' | 'gallery' — dilaporkan aplikasi.
     */
    public function storeReportPhoto(Report $report, UploadedFile $file, string $source = 'camera'): Attachment
    {
        // Jenis & ukuran berkas diperiksa LEBIH DULU. Bila batas foto yang
        // diperiksa duluan, berkas bukan-gambar yang diunggah ke laporan yang
        // masih kosong akan lolos pemeriksaan jenis sama sekali — dan pesan
        // galatnya pun salah ("maksimal 3 foto" untuk sebuah PDF).
        $this->assertAcceptable($file);
        $this->assertWithinPhotoLimit($report);

        // #21 — foto warga wajib dari kamera. Ditegakkan di server meski
        // aplikasi sudah tidak menawarkan galeri: aplikasi dapat dimodifikasi,
        // dan permintaan dapat dikirim langsung ke API.
        if ($source !== Attachment::SOURCE_CAMERA) {
            throw new SubmissionException(
                'Foto laporan harus diambil langsung dari kamera agar lokasi dan waktu tercatat.'
            );
        }

        return $this->store($report, $file, Attachment::KIND_REPORT, $source);
    }

    /**
     * Disk yang menunjuk bucket tertentu.
     *
     * Untuk disk `minio`, bucket dapat berbeda per paket meski kredensial
     * servernya sama, jadi disk dibangun ulang dengan bucket yang diminta.
     * Disk lain (mis. `local` saat pengujian) tidak mengenal bucket dan
     * dipakai apa adanya.
     */
    protected function diskFor(string $disk, ?string $bucket): Filesystem
    {
        if ($disk === 'minio' && $bucket !== null && class_exists(MinioDisk::class)) {
            return MinioDisk::make($bucket);
        }

        return Storage::disk($disk);
    }

    /**
     * Simpan foto bukti tindak lanjut.
     *
     * Sumber bebas — lihat catatan kelas. Yang dicatat adalah penandanya.
     *
     * `$caption` adalah keterangan petugas, opsional. Ia ikut terbaca warga
     * lewat linimasa, sama seperti isi tanggapan petugas.
     */
    public function storeEvidencePhoto(
        Report $report,
        // Null bila laporan belum punya tanggapan publik sama sekali (BUG-010);
        // fotonya tetap tersimpan, hanya tidak menempel ke langkah linimasa.
        ?Response $response,
        UploadedFile $file,
        string $source = 'unknown',
        ?string $caption = null,
    ): Attachment {
        $this->assertAcceptable($file);

        return $this->store($report, $file, Attachment::KIND_EVIDENCE, $source, $response, self::normalizeCaption($caption));
    }

    /**
     * Keterangan kosong atau berisi spasi saja disimpan sebagai NULL.
     *
     * Panel mengirim kolom isiannya meski tidak diisi; tanpa ini linimasa
     * menggambar wadah keterangan kosong di bawah foto.
     */
    public static function normalizeCaption(?string $caption): ?string
    {
        $caption = $caption === null ? '' : trim($caption);

        return $caption === '' ? null : $caption;
    }

    protected function store(
        Report $report,
        UploadedFile $file,
        string $kind,
        string $source,
        ?Response $response = null,
        ?string $caption = null,
    ): Attachment {
        $disk = (string) config('nawasara-aspirations.storage.disk', 'minio');
        $bucket = (string) config('nawasara-aspirations.storage.bucket') ?: null;

        // MIME dari ISI berkas (finfo), sudah dibatasi assertAcceptable().
        // Ekstensi diturunkan dari sini, BUKAN dari nama berkas kiriman klien
        // (audit keamanan 15 Oktober 2026, R/13 daftar injeksi): nama itu
        // sepenuhnya dikendalikan pemanggil.
        $mime = (string) $file->getMimeType();
        $extension = ImageSanitizer::extensionFor($mime)
            ?? throw new SubmissionException('Berkas harus berupa gambar JPG, PNG, atau WebP.');

        // EXIF dibaca dari berkas ASLI, sebelum metadata dibuang: kolom
        // captured_* tetap terisi untuk verifikator seperti sebelumnya.
        $exif = $this->readExif($file);

        // Audit keamanan 15 Oktober 2026, temuan S11: yang disimpan adalah
        // salinan TANPA metadata. Foto ini disajikan ke warga lain (feed dan
        // detail publik), dan EXIF GPS di dalamnya membuka koordinat persis
        // yang sengaja tidak dikirim resource publik.
        //
        // Gagal diproses berarti DITOLAK, bukan disimpan apa adanya: menyimpan
        // berkas asli berarti menyimpan GPS-nya.
        try {
            $contents = ImageSanitizer::strip($file->getRealPath(), $mime);
        } catch (\Throwable $e) {
            report($e);

            throw new SubmissionException('Foto tidak dapat diproses. Coba ambil ulang fotonya.');
        }

        // Kunci objek disusun agar mudah ditelusuri manusia saat memeriksa
        // bucket, dan ULID di ujungnya mencegah dua unggahan bertabrakan.
        $path = sprintf(
            'aspirations/%s/%s/%s/%s.%s',
            $report->received_at->format('Y'),
            $report->received_at->format('m'),
            $report->code,
            (string) Str::ulid(),
            $extension,
        );

        // Bucket paket ini, bukan bucket bawaan Vault. MinioDisk membangunnya
        // dari kredensial yang sama; yang berbeda hanya tujuannya.
        $this->diskFor($disk, $bucket)->put($path, $contents);

        return Attachment::create([
            'report_id' => $report->id,
            'response_id' => $response?->id,

            // Dicatat per baris, bukan diasumsikan dari config — kalau
            // penyimpanan pindah, berkas lama tetap ketemu. Bucket ikut
            // dicatat karena alasan yang sama: mengubah bucket di config
            // tidak boleh membuat foto lama tak terbaca.
            'disk' => $disk,
            'bucket' => $bucket,
            'path' => $path,

            // Ukuran dan checksum milik berkas YANG DISIMPAN (tanpa
            // metadata), bukan unggahan asli: keduanya dipakai memeriksa
            // keutuhan objek di bucket.
            'mime' => $mime,
            'size' => strlen($contents),
            'checksum_sha256' => hash('sha256', $contents),

            'kind' => $kind,
            'source' => $source,
            'caption' => $caption,

            // ⚠️ NULL berarti TIDAK DIKETAHUI, bukan mencurigakan. WhatsApp
            // membuang EXIF, dan banyak ponsel mematikan penandaan lokasi.
            // Memperlakukan NULL sebagai sinyal akan menandai hampir semua foto
            // bukti, sehingga penandanya kehilangan arti.
            'captured_at' => $exif['captured_at'],
            'captured_lat' => $exif['lat'],
            'captured_lng' => $exif['lng'],
        ]);
    }

    /** Foto per laporan dibatasi (#), divalidasi di SERVER bukan hanya aplikasi. */
    protected function assertWithinPhotoLimit(Report $report): void
    {
        $max = Settings::photosPerReport();

        $alreadyToday = $report->attachments()->where('kind', Attachment::KIND_REPORT)->count();

        if ($alreadyToday >= $max) {
            throw new SubmissionException("Maksimal {$max} foto per laporan.");
        }
    }

    protected function assertAcceptable(UploadedFile $file): void
    {
        $maxKb = Settings::photoMaxKb();

        if ($file->getSize() > $maxKb * 1024) {
            throw new SubmissionException(
                'Ukuran foto melebihi '.round($maxKb / 1024, 1).' MB.'
            );
        }

        // Diperiksa dari ISI berkas, bukan dari ekstensi atau header yang
        // dikirim pemanggil — keduanya dapat dipalsukan.
        if (! in_array($file->getMimeType(), ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new SubmissionException('Berkas harus berupa gambar JPG, PNG, atau WebP.');
        }
    }

    /**
     * Baca waktu & koordinat dari EXIF.
     *
     * Dibungkus penuh: berkas tanpa EXIF, EXIF rusak, atau ekstensi `exif` yang
     * tidak terpasang tidak boleh menggagalkan unggahan. Foto tetap berharga
     * meski penandanya tidak ada.
     */
    protected function readExif(UploadedFile $file): array
    {
        $empty = ['captured_at' => null, 'lat' => null, 'lng' => null];

        if (! function_exists('exif_read_data') || $file->getMimeType() !== 'image/jpeg') {
            return $empty;
        }

        try {
            $data = @exif_read_data($file->getRealPath());
        } catch (\Throwable) {
            return $empty;
        }

        if (! is_array($data)) {
            return $empty;
        }

        $takenAt = $data['DateTimeOriginal'] ?? $data['DateTime'] ?? null;

        return [
            'captured_at' => $takenAt ? $this->parseExifTime($takenAt) : null,
            'lat' => $this->gpsToDecimal($data, 'GPSLatitude', 'GPSLatitudeRef'),
            'lng' => $this->gpsToDecimal($data, 'GPSLongitude', 'GPSLongitudeRef'),
        ];
    }

    /** EXIF memakai "2026:08:15 10:30:00" — bukan format yang dikenal Carbon. */
    protected function parseExifTime(string $value): ?Carbon
    {
        try {
            return Carbon::createFromFormat('Y:m:d H:i:s', $value);
        } catch (\Throwable) {
            return null;
        }
    }

    /** GPS EXIF disimpan sebagai derajat/menit/detik dalam bentuk pecahan. */
    protected function gpsToDecimal(array $exif, string $key, string $refKey): ?float
    {
        if (empty($exif[$key]) || ! is_array($exif[$key])) {
            return null;
        }

        $divide = function ($fraction) {
            if (! str_contains((string) $fraction, '/')) {
                return (float) $fraction;
            }

            [$numerator, $denominator] = explode('/', (string) $fraction);

            return (float) $denominator === 0.0 ? 0.0 : (float) $numerator / (float) $denominator;
        };

        $degrees = $divide($exif[$key][0] ?? 0);
        $minutes = $divide($exif[$key][1] ?? 0);
        $seconds = $divide($exif[$key][2] ?? 0);

        $value = $degrees + ($minutes / 60) + ($seconds / 3600);

        // S dan W bernilai negatif — Ponorogo ada di lintang selatan, jadi
        // melewatkan ini akan menempatkan setiap laporan di belahan bumi utara.
        $ref = strtoupper((string) ($exif[$refKey] ?? ''));

        return in_array($ref, ['S', 'W'], true) ? -$value : $value;
    }
}
