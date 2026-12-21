<?php

namespace Nawasara\Aspirations;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Nawasara\Aspirations\Console\BackfillDistrictsCommand;
use Nawasara\Aspirations\Console\StripPhotoMetadataCommand;
use Nawasara\Aspirations\Contracts\GeocodingProvider;
use Nawasara\Aspirations\Jobs\AutoCloseJob;
use Nawasara\Aspirations\Jobs\CheckSlaJob;
use Nawasara\Aspirations\Jobs\CheckVerificationDueJob;
use Nawasara\Aspirations\Jobs\SendSlaRemindersJob;
use Nawasara\Aspirations\Services\Geocoding\GoogleGeocoder;
use Nawasara\Aspirations\Services\Geocoding\NullGeocoder;
use Nawasara\Aspirations\Support\CitizenReadLimits;
use Symfony\Component\Finder\Finder;

class AspirationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerGeocoder();

        $this->mergeConfigFrom(
            __DIR__.'/../config/nawasara-aspirations.php',
            'nawasara-aspirations'
        );
    }

    /**
     * Penyedia geocoding, dipilih dari config.
     *
     * Bawaannya NullGeocoder — sistem berjalan penuh tanpa kunci Google.
     * Menukar penyedia (Nominatim, layanan dalam negeri) cukup menambah satu
     * cabang di sini; GeocodeReportJob tidak berubah sama sekali.
     */
    protected function registerGeocoder(): void
    {
        $this->app->bind(GeocodingProvider::class, function () {
            return match (config('nawasara-aspirations.geocoding.provider', 'null')) {
                'google' => new GoogleGeocoder,
                default => new NullGeocoder,
            };
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'nawasara-aspirations');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        // Guarded — view:cache jatuh kalau path komponen tidak ada.
        if (is_dir(__DIR__.'/../resources/views/components')) {
            Blade::anonymousComponentPath(
                __DIR__.'/../resources/views/components',
                'nawasara-aspirations'
            );
        }

        $this->registerLivewire();
        $this->registerPhotoRoute();
        $this->registerPublicRoutes();
        // Limiter didaftarkan SEBELUM rute warga yang memakainya.
        $this->registerRateLimiters();
        $this->registerCitizenRoutes();
        $this->registerStaffRoutes();
        // Scope SEBELUM rutenya: UI token menyaring scope yang tak terdaftar.
        $this->registerApiScopes();
        $this->registerApiRoutes();
        $this->registerSchedule();

        $this->publishes([
            __DIR__.'/../config/nawasara-aspirations.php' => config_path('nawasara-aspirations.php'),
        ], 'nawasara-aspirations-config');
    }

    /**
     * Halaman panel di Nawasara — HANYA konfigurasi dan pemantauan.
     *
     * Penanganan laporan (disposisi, tanggapan, verifikasi Kabid) ada di panel
     * Next.js lewat `api.staff`. Yang di sini adalah hal-hal yang tidak masuk
     * akal dipindah ke aplikasi lain: mengubah angka kebijakan, mengelola
     * kategori, dan melihat keadaan laporan secara keseluruhan.
     */
    public function registerLivewire(): void
    {
        $namespace = 'Nawasara\\Aspirations\\Livewire';
        $basePath = __DIR__.'/Livewire';

        if (! is_dir($basePath)) {
            return;
        }

        $finder = new Finder;
        $finder->files()->in($basePath)->name('*.php');

        foreach ($finder as $file) {
            $relativePath = str_replace('/', '\\', $file->getRelativePathname());
            $class = $namespace.'\\'.Str::beforeLast($relativePath, '.php');

            if (class_exists($class)) {
                $alias = 'nawasara-aspirations.'.
                    Str::of($relativePath)
                        ->replace('.php', '')
                        ->replace('\\', '.')
                        ->replace('/', '.')
                        ->explode('.')
                        ->map(fn ($segment) => Str::kebab($segment))
                        ->join('.');

                Livewire::component($alias, $class);
            }
        }
    }

    /**
     * Penjadwalan job SLA.
     *
     * Memakai `$schedule->call()`, BUKAN `$schedule->command()` — console
     * command yang didaftarkan dari paket tidak selalu muncul di kernel Artisan
     * saat scheduler boot, dan kegagalannya diam-diam (CLAUDE.md §7).
     */
    protected function registerSchedule(): void
    {
        // Command dijalankan tangan, bukan penjadwal — jadi mendaftarkannya
        // lewat commands() aman di sini. (Untuk JADWAL, pola paket ini tetap
        // $schedule->call(); lihat catatan pada blok penjadwal di bawah.)
        if ($this->app->runningInConsole()) {
            $this->commands([
                BackfillDistrictsCommand::class,
                StripPhotoMetadataCommand::class,
            ]);
        }

        $this->app->booted(function () {
            if (! $this->app->runningInConsole()) {
                return;
            }

            if (! config('nawasara-aspirations.scheduler.enabled', true)) {
                return;
            }

            $schedule = $this->app->make(Schedule::class);

            // Tiap jam: memeriksa DUA rentang sekaligus (tanggapan pertama dan
            // penyelesaian). Sejam cukup rapat untuk SLA berhari-hari, dan
            // tidak membebani basis data.
            //
            // ⚠️ Kategori Bencana berjanji 3 jam. Bila kategori seperti itu
            // dipakai, pemeriksaan per jam berarti eskalasi bisa terlambat
            // sampai 59 menit — perlu ditinjau sebelum kategori berjam aktif.
            $schedule->call(fn () => CheckSlaJob::dispatch())
                ->name('nawasara-aspirations:check-sla')
                ->hourly()
                ->withoutOverlapping(10);

            // Peringatan tenggat ke petugas OPD. Tiap jam, sesuai jendela
            // terkecilnya (SlaReminderPlan::MIN_WINDOW_HOURS = 1): jadwal yang
            // lebih jarang dapat melompati jendela peringatan sama sekali.
            if (config('nawasara-aspirations.sla_reminders.enabled', true)) {
                $schedule->call(fn () => SendSlaRemindersJob::dispatch())
                    ->name('nawasara-aspirations:sla-reminders')
                    ->hourly()
                    ->withoutOverlapping(10);
            }

            $schedule->call(fn () => CheckVerificationDueJob::dispatch())
                ->name('nawasara-aspirations:check-verification')
                ->hourly()
                ->withoutOverlapping(10);

            // Harian. WAJIB ber-timezone: app.timezone = UTC, sehingga tanpa
            // ini "jam 2 pagi" jatuh pukul 9 pagi WIB — di tengah jam kerja,
            // saat petugas sedang membuka panelnya.
            $schedule->call(fn () => AutoCloseJob::dispatch())
                ->name('nawasara-aspirations:auto-close')
                ->dailyAt('02:00')
                ->timezone('Asia/Jakarta')
                ->withoutOverlapping(10);
        });
    }

    /**
     * Rute panel staf — di belakang `api.staff` (JWT realm pegawai).
     *
     * Prefix dipisah dari jalur warga (`/staff` vs `/aspirations`) supaya
     * tidak ada endpoint yang tanpa sengaja dapat dicapai dua jenis token.
     * Batas antara "milik warga" dan "milik OPD" harus terlihat dari URL-nya.
     */
    /**
     * Foto laporan, dialirkan dari MinIO lewat Nawasara.
     *
     * Dijaga tanda tangan URL, bukan login: tag <img> di web tidak dapat
     * mengirim header token, sama seperti presigned URL MinIO yang
     * digantikannya. Tanda tangannya RELATIF (`signed:relative`) supaya tidak
     * gagal ketika Cloudflare atau nginx mengubah host atau skema.
     *
     * ⚠️ Di luar grup `api` dan `web`, jadi SubstituteBindings dipasang
     * sendiri. Tanpanya `{attachment}` tidak diubah menjadi model, controller
     * menerima objek kosong, dan setiap foto dijawab 404 tanpa sebab yang
     * terlihat. Tanpa sesi dan cookie: foto tidak butuh keduanya.
     */
    protected function registerPhotoRoute(): void
    {
        $prefix = (string) config('nawasara-api.route.prefix', 'api/v1').'/aspirations';

        Route::prefix($prefix)
            ->middleware(['signed:relative', \Illuminate\Routing\Middleware\SubstituteBindings::class])
            ->get('photos/{attachment}', Http\Api\PhotoController::class)
            ->name('nawasara-aspirations.photo');
    }

    protected function registerStaffRoutes(): void
    {
        $prefix = (string) config('nawasara-api.route.prefix', 'api/v1').'/staff/aspirations';

        Route::prefix($prefix)
            ->middleware(['api', 'api.staff'])
            ->name('nawasara-aspirations.staff.')
            ->group(__DIR__.'/../routes/staff.php');

        // Satu-satunya rute staf yang TIDAK menuntut baris `users`: ASN yang
        // login ke panel sebelum diajukan sebagai petugas harus tetap mendapat
        // jawaban yang menjelaskan keadaannya, bukan 403 kosong. Lihat
        // StaffMeController.
        Route::prefix($prefix)
            ->middleware(['api', 'api.staff.identity'])
            ->name('nawasara-aspirations.staff.')
            ->get('me', Http\Api\StaffMeController::class)
            ->name('me');
    }

    /**
     * Scope token aplikasi untuk routes/api.php.
     *
     * Guard class_exists, bukan dependency composer: paket ini tetap jalan
     * tanpa nawasara/api, hanya endpoint tokennya yang absen.
     */
    public function registerApiScopes(): void
    {
        if (! class_exists(\Nawasara\Api\Support\ScopeRegistry::class)) {
            return;
        }

        $registry = $this->app->make(\Nawasara\Api\Support\ScopeRegistry::class);

        $registry->register(
            'aspirations.opd-admin.read',
            'Admin OPD Lapor GO: daftar OPD beserta adminnya, dan data pegawai SIMAS per NIP di satu OPD. '
            .'Hanya NIP, nama, dan jabatan. Read-only.',
        );

        $registry->register(
            'aspirations.opd-admin.write',
            'Mengangkat dan mencabut admin OPD Lapor GO (peran lapor-opd-admin) per NIP. '
            .'Hanya pegawai yang menurut SIMAS bekerja di OPD itu. Pasangi IP allow-list pada token ini.',
        );
    }

    /**
     * Mount routes/api.php di /api/v1/aspirations, di belakang token aplikasi.
     */
    public function registerApiRoutes(): void
    {
        if (! class_exists(\Nawasara\Api\ApiServiceProvider::class)) {
            return;
        }

        Route::prefix((string) config('nawasara-api.route.prefix', 'api/v1').'/aspirations')
            ->middleware(['api', 'api.auth', 'api.log'])
            ->name('nawasara-api.aspirations.')
            ->group(__DIR__.'/../routes/api.php');
    }

    /**
     * Rute aplikasi warga — di belakang `api.citizen` (JWT realm warga),
     * BUKAN `api.auth`.
     *
     * Prefix mengikuti config nawasara/api supaya seluruh endpoint warga
     * berada di bawah satu awalan yang sama; aplikasi cukup tahu satu alamat
     * dasar.
     *
     * `throttle:nawasara-citizen` memakai limiter yang sudah didaftarkan
     * nawasara/api dan dikunci pada `sub`, bukan IP — puluhan ribu ponsel
     * warga berbagi IP operator, sehingga pembatasan per-IP akan menghukum
     * warga yang tidak melakukan apa-apa.
     */
    protected function registerCitizenRoutes(): void
    {
        $prefix = (string) config('nawasara-api.route.prefix', 'api/v1').'/aspirations';

        Route::prefix($prefix)
            ->middleware(['api', 'api.citizen', 'throttle:nawasara-citizen'])
            ->name('nawasara-aspirations.citizen.')
            ->group(__DIR__.'/../routes/citizen.php');
    }

    /**
     * Limiter khusus untuk endpoint yang membaca laporan warga LAIN.
     *
     * Audit keamanan 15 Oktober 2026, temuan T5: `similar` dapat dipakai
     * menyapu wilayah, dan kode laporan berurutan dapat ditebak lewat detail
     * publik. Batasnya di config `rate_limits`; uraiannya di CitizenReadLimits.
     */
    protected function registerRateLimiters(): void
    {
        foreach (['similar', 'public_detail'] as $kind) {
            RateLimiter::for("nawasara-aspirations-{$kind}", function (Request $request) use ($kind) {
                $cfg = (array) config("nawasara-aspirations.rate_limits.{$kind}", []);

                return CitizenReadLimits::build(
                    "asp-{$kind}",
                    $request->attributes->get('citizen_sub'),
                    (string) $request->ip(),
                    (int) ($cfg['per_minute'] ?? 0),
                    (int) ($cfg['per_day'] ?? 0),
                    (int) ($cfg['ip_per_day'] ?? 0),
                );
            });
        }
    }

    /**
     * Rute TERBUKA — tanpa akun sama sekali.
     *
     * Hanya peta laporan yang ada di sini, dan itu keputusan sadar: peta
     * adalah informasi publik yang manfaatnya justru berkurang bila hanya
     * terlihat pemilik akun. Menambahkan endpoint lain ke berkas ini berarti
     * membuka data warga ke internet — jangan lakukan tanpa memeriksa ulang
     * apa yang keluar dari Resource-nya.
     *
     * ⚠️ Pembatasan per-IP, bukan per-`sub`. Tanpa akun tidak ada identitas
     * untuk dikunci, jadi IP adalah satu-satunya pegangan — meski ia
     * menghukum warga yang berbagi IP operator. Batasnya karena itu dibuat
     * longgar: menahan pengambilan massal, bukan pemakaian wajar.
     *
     * Daftarnya sendiri murah — hitungan teragregat, bukan baris laporan.
     */
    protected function registerPublicRoutes(): void
    {
        $prefix = (string) config('nawasara-api.route.prefix', 'api/v1').'/aspirations';

        Route::prefix($prefix)
            ->middleware(['api', 'throttle:120,1'])
            ->name('nawasara-aspirations.public.')
            ->group(__DIR__.'/../routes/public.php');
    }
}
