<?php

namespace App\Http\Controllers\Karyawan;

use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\LokasiAbsensi;
use App\Models\QrAbsensi;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controller untuk mengelola absensi karyawan (scan QR, riwayat, izin)
 */
class AbsensiController extends Controller
{
    /**
     * Menampilkan halaman scan absensi lengkap dengan data absensi hari ini,
     * status izin, dan pengecekan otomatis alpha jika melebihi jam shift.
     *
     * @return Response
     */
    public function index(): Response
    {
        // Ambil data karyawan dari user yang sedang login
        $karyawan = Auth::user()->karyawan;
        if (!$karyawan) abort(403); // Jika bukan karyawan, tampilkan error 403

        $today = Carbon::today()->toDateString();
        $now   = Carbon::now();

        // === Auto mark alpha jika jam sudah lewat dan belum ada absensi ===
        $shift = $karyawan->shift;
        if ($shift) {
            $jamMasukShift = Carbon::createFromFormat('H:i:s', $shift->jam_masuk);
            $sudahLewat    = $now->gt($jamMasukShift); // Apakah sekarang sudah melewati jam masuk shift?

            $absensiAda = Absensi::where('id_karyawan', $karyawan->id_karyawan)
                ->where('tanggal', $today)
                ->exists();

            // Jika sudah waktunya masuk tapi karyawan belum absen sama sekali -> buatkan alpha
            if ($sudahLewat && !$absensiAda) {
                Absensi::create([
                    'id_karyawan'   => $karyawan->id_karyawan,
                    'tanggal'       => $today,
                    'jam_masuk'     => null,
                    'jam_pulang'    => null,
                    'status'        => 'alpha',
                    'keterlambatan' => 0,
                    'keterangan'    => 'Tidak hadir tanpa keterangan',
                ]);
            }
        }

        // Ambil data absensi hari ini (jika ada)
        $absensiHariIni = Absensi::where('id_karyawan', $karyawan->id_karyawan)
            ->where('tanggal', $today)
            ->first();

        // Cek apakah ada pengajuan izin/sakit/cuti untuk hari ini
        $pengajuanHariIni = Absensi::where('id_karyawan', $karyawan->id_karyawan)
            ->where('tanggal', $today)
            ->whereIn('status', ['izin', 'sakit', 'cuti'])
            ->first();

        // Status pengajuan: disetujui jika jam_masuk tidak null (artinya sudah di-approve admin)
        $izinDisetujui = $pengajuanHariIni && $pengajuanHariIni->jam_masuk !== null;
        $adaPengajuanPending = $pengajuanHariIni && $pengajuanHariIni->jam_masuk === null;
        $isAlpha = $absensiHariIni?->status === 'alpha';

        return Inertia::render('karyawan/absensi/scan', [
            'absensiHariIni'      => $absensiHariIni,
            'sudahMasuk'          => $absensiHariIni?->jam_masuk !== null,
            'sudahPulang'         => $absensiHariIni?->jam_pulang !== null,
            'izinDisetujui'       => $izinDisetujui,
            'isAlpha'             => $isAlpha,
            'adaPengajuanPending' => $adaPengajuanPending, // Menandakan pengajuan masih pending
            'pengajuanHariIni'    => $pengajuanHariIni ? [
                'status'     => $pengajuanHariIni->status,
                'statusIzin' => $izinDisetujui ? 'disetujui' : 'pending',
                'keterangan' => $pengajuanHariIni->keterangan,
            ] : null,
        ]);
    }

    /**
     * Proses scan QR — dipanggil via AJAX dari halaman scan.
     * Menangani absensi masuk dan pulang, termasuk validasi token, lokasi radius, dan keterlambatan.
     *
     * @param Request $request Berisi token, latitude, longitude
     * @return JsonResponse
     */
    public function scan(Request $request): JsonResponse
    {
        // Validasi input dari client
        $request->validate([
            'token'     => ['required', 'string'],
            'latitude'  => ['required', 'numeric'],
            'longitude' => ['required', 'numeric'],
        ]);

        $karyawan = Auth::user()->karyawan;
        $qr = QrAbsensi::where('token', $request->token)->first();

        // 1. Validasi QR code
        if (! $qr) {
            return response()->json(['message' => 'QR Code tidak valid.'], 422);
        }

        if (! $qr->isValid()) {
            return response()->json(['message' => 'QR Code sudah kedaluwarsa atau sudah digunakan.'], 422);
        }

        // 2. Validasi lokasi aktif
        $lokasiAktif = LokasiAbsensi::where('is_aktif', true)->get();

        if ($lokasiAktif->isEmpty()) {
            return response()->json(['message' => 'Belum ada lokasi absensi yang dikonfigurasi.'], 422);
        }

        // Cek apakah posisi karyawan berada dalam radius minimal salah satu lokasi aktif
        $dalamRadius = $lokasiAktif->contains(fn($lokasi) =>
            $lokasi->dalamRadius($request->latitude, $request->longitude)
        );

        if (! $dalamRadius) {
            return response()->json(['message' => 'Anda berada di luar area absensi yang diizinkan.'], 422);
        }

        $today       = Carbon::today()->toDateString();
        $jamSekarang = Carbon::now()->format('H:i:s');
        $keterlambatan = 0;

        // 3. Proses berdasarkan tipe QR: masuk atau pulang
        if ($qr->tipe === 'masuk') {
            // Cek apakah sudah absen masuk hari ini
            $sudahAbsen = Absensi::where('id_karyawan', $karyawan->id_karyawan)
                ->where('tanggal', $today)
                ->whereNotNull('jam_masuk')
                ->exists();

            if ($sudahAbsen) {
                return response()->json(['message' => 'Anda sudah melakukan absensi masuk hari ini.'], 422);
            }

            // Hitung keterlambatan berdasarkan shift karyawan
            $shift         = $karyawan->shift;
            $keterlambatan = Absensi::hitungKeterlambatan(
                $jamSekarang,
                $shift->jam_masuk,
                $shift->toleransi_menit
            );

            // Simpan absensi masuk
            Absensi::updateOrCreate(
                ['id_karyawan' => $karyawan->id_karyawan, 'tanggal' => $today],
                [
                    'jam_masuk'       => $jamSekarang,
                    'status'          => 'hadir', // Status default hadir, nanti bisa diubah admin jika izin
                    'keterlambatan'   => $keterlambatan,
                    'latitude_masuk'  => $request->latitude,
                    'longitude_masuk' => $request->longitude,
                ]
            );

            $pesan = $keterlambatan > 0
                ? "Absensi masuk berhasil. Anda terlambat {$keterlambatan} menit."
                : 'Absensi masuk berhasil. Tepat waktu!';
        } else { // tipe pulang
            // Cek apakah sudah absen masuk terlebih dahulu
            $absensi = Absensi::where('id_karyawan', $karyawan->id_karyawan)
                ->where('tanggal', $today)
                ->whereNotNull('jam_masuk')
                ->first();

            if (! $absensi) {
                return response()->json(['message' => 'Anda belum melakukan absensi masuk hari ini.'], 422);
            }

            if ($absensi->jam_pulang) {
                return response()->json(['message' => 'Anda sudah melakukan absensi pulang hari ini.'], 422);
            }

            // Update absensi dengan jam pulang
            $absensi->update([
                'jam_pulang'       => $jamSekarang,
                'latitude_pulang'  => $request->latitude,
                'longitude_pulang' => $request->longitude,
            ]);

            $pesan = 'Absensi pulang berhasil. Sampai jumpa besok!';
        }

        // Tandai QR sudah terpakai (tidak bisa dipakai lagi)
        $qr->markAsUsed();

        return response()->json([
            'message'       => $pesan,
            'tipe'          => $qr->tipe,
            'jam'           => Carbon::now()->format('H:i'),
            'keterlambatan' => $qr->tipe === 'masuk' ? $keterlambatan : null,
        ]);
    }

    /**
     * Menampilkan riwayat absensi karyawan per bulan/tahun beserta rekap kehadiran.
     *
     * @param Request $request
     * @return Response
     */
    public function riwayat(Request $request): Response
    {
        $karyawan = Auth::user()->karyawan;
        // Ambil filter bulan dan tahun dari request, default bulan/tahun saat ini
        $bulan    = $request->input('bulan', Carbon::now()->month);
        $tahun    = $request->input('tahun', Carbon::now()->year);

        // Ambil data absensi sesuai bulan & tahun
        $absensi = Absensi::where('id_karyawan', $karyawan->id_karyawan)
            ->whereMonth('tanggal', $bulan)
            ->whereYear('tanggal', $tahun)
            ->orderBy('tanggal', 'desc')
            ->get();

        // Hitung rekap jumlah berdasarkan status
        $rekap = [
            'hadir'          => $absensi->where('status', 'hadir')->count(),
            'izin'           => $absensi->where('status', 'izin')->count(),
            'sakit'          => $absensi->where('status', 'sakit')->count(),
            'alpha'          => $absensi->where('status', 'alpha')->count(),
            'cuti'           => $absensi->where('status', 'cuti')->count(),
            'total_terlambat'=> $absensi->sum('keterlambatan'),
        ];

        return Inertia::render('karyawan/absensi/riwayat', [
            'absensi' => $absensi,
            'rekap'   => $rekap,
            'filters' => compact('bulan', 'tahun'),
        ]);
    }

    /**
     * Mengunduh file QR Code dalam bentuk SVG untuk tipe masuk atau pulang.
     * Hanya tersedia untuk QR yang dibuat hari ini.
     *
     * @param string $tipe 'masuk' atau 'pulang'
     * @return \Illuminate\Http\Response
     */
    public function downloadQr(string $tipe)
    {
        // Hanya menerima tipe 'masuk' atau 'pulang'
        abort_unless(in_array($tipe, ['masuk', 'pulang']), 404);

        $qr = QrAbsensi::where('tanggal', Carbon::today()->toDateString())
            ->where('tipe', $tipe)
            ->first();

        // Pastikan QR ditemukan dan memiliki path file
        abort_unless($qr && $qr->qr_path, 404, 'QR Code belum tersedia.');

        // Periksa apakah file benar-benar ada di storage
        abort_unless(\Illuminate\Support\Facades\Storage::disk('public')->exists($qr->qr_path), 404);

        $filename = "QR-Absensi-{$tipe}-" . Carbon::today()->format('d-m-Y') . '.svg';

        return \Illuminate\Support\Facades\Storage::disk('public')->download($qr->qr_path, $filename);
    }

    /**
     * Mengajukan izin (sakit, cuti, izin) pada tanggal tertentu.
     * Data disimpan ke tabel absensi, status akan pending sampai disetujui admin.
     *
     * @param Request $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function ajukanIzin(Request $request)
    {
        $request->validate([
            'tanggal'    => ['required', 'date'],
            'status'     => ['required', 'in:izin,sakit,cuti'],
            'keterangan' => ['required', 'string', 'max:500'],
        ]);

        $karyawan = Auth::user()->karyawan;

        // Simpan atau update (jika sudah ada data untuk tanggal tersebut)
        Absensi::updateOrCreate(
            [
                'id_karyawan' => $karyawan->id_karyawan,
                'tanggal'     => $request->tanggal,
            ],
            [
                'status'      => $request->status,
                'keterangan'  => $request->keterangan,
                // jam_masuk dan jam_pulang dibiarkan null sampai admin menyetujui
            ]
        );

        return back()->with('success', 'Pengajuan ' . $request->status . ' berhasil dikirim.');
    }
}