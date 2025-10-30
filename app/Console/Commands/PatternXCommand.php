<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;

class PatternXCommand extends Command
{
    protected $signature = 'pattern:x {--crud}';
    protected $description = 'Cetak pola X 7x7 atau jalankan CRUD employees dengan S3 & Redis.';

    public function handle()
    {
        if ($this->option('crud')) {
            $this->info("=== MENU CRUD EMPLOYEES ===");
            $this->menuCRUD();
        } else {
            $this->printPattern();
        }
    }


    private function printPattern()
    {
        $this->info("\nPola Huruf X 7x7:\n");

        $n = 7;
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                echo ($i == $j || $i + $j == $n - 1) ? "X " : "O ";
            }
            echo PHP_EOL;
        }
    }


    private function menuCRUD()
    {
        while (true) {
            $this->line("\n1. Tambah Data");
            $this->line("2. Lihat Semua Data");
            $this->line("3. Update Data");
            $this->line("4. Hapus Data");
            $this->line("5. Keluar");

            $pilih = $this->ask("Pilih menu (1-5)");

            match ($pilih) {
                '1' => $this->tambahData(),
                '2' => $this->lihatData(),
                '3' => $this->updateData(),
                '4' => $this->hapusData(),
                '5' => exit($this->info("Keluar dari CRUD CLI.")),
                default => $this->error("Pilihan tidak valid!"),
            };
        }
    }


    private function tambahData()
    {
        $nomor   = $this->ask("Masukkan Nomor Pegawai");
        $nama    = $this->ask("Masukkan Nama");
        $jabatan = $this->ask("Masukkan Jabatan");
        $talahir = $this->ask("Masukkan Tanggal Lahir (YYYY-MM-DD)");
        $photo   = $this->ask("Masukkan path foto (lokal, opsional)");

        $photoUrl = $this->uploadFoto($photo);

        $id = DB::table('employees')->insertGetId([
            'nomor' => $nomor,
            'nama' => $nama,
            'jabatan' => $jabatan,
            'talahir' => $talahir,
            'photo_upload_path' => $photoUrl,
            'created_on' => now(),
            'created_by' => 'CLI',
        ]);

        $data = DB::table('employees')->find($id);
        $this->saveToRedis($data);

        $this->info("Data karyawan berhasil ditambahkan dan disimpan ke Redis.");
    }


    private function lihatData()
    {
        $data = DB::table('employees')->get();

        if ($data->isEmpty()) {
            $this->warn("Belum ada data.");
            return;
        }

        $this->table(
            ['ID', 'Nomor', 'Nama', 'Jabatan', 'Tanggal Lahir', 'Foto'],
            $data->map(fn($d) => [
                $d->id,
                $d->nomor,
                $d->nama,
                $d->jabatan,
                $d->talahir,
                $d->photo_upload_path
            ])
        );
    }


    private function updateData()
    {
        $id = $this->ask("Masukkan ID karyawan yang mau diupdate");
        $emp = DB::table('employees')->find($id);

        if (!$emp) {
            $this->error("Data tidak ditemukan!");
            return;
        }

        $nama    = $this->ask("Nama baru ({$emp->nama})", $emp->nama);
        $jabatan = $this->ask("Jabatan baru ({$emp->jabatan})", $emp->jabatan);
        $photo   = $this->ask("Path foto baru (opsional)");

        $photoUrl = $this->uploadFoto($photo, $emp->photo_upload_path);

        DB::table('employees')->where('id', $id)->update([
            'nama' => $nama,
            'jabatan' => $jabatan,
            'photo_upload_path' => $photoUrl,
            'updated_on' => now(),
            'updated_by' => 'CLI',
        ]);

        $data = DB::table('employees')->find($id);
        $this->saveToRedis($data);

        $this->info(" Data berhasil diupdate dan Redis diperbarui.");
    }


    private function hapusData()
    {
        $id = $this->ask("Masukkan ID karyawan yang mau dihapus");
        $emp = DB::table('employees')->find($id);

        if (!$emp) {
            $this->error("Data tidak ditemukan!");
            return;
        }

        DB::table('employees')->where('id', $id)->delete();
        $this->deleteFromRedis($emp->nomor);

        $this->info("Data berhasil dihapus dan Redis dibersihkan.");
    }


    private function uploadFoto($photo, $oldPath = null)
    {

        if (!$photo || !file_exists($photo)) {
            return $oldPath;
        }

        try {
            $fileName = 'photos/' . basename($photo);

            /** @var \Illuminate\Filesystem\FilesystemAdapter $s3 */
            $s3 = Storage::disk('s3');


            $s3->put($fileName, file_get_contents($photo), 'public');


            $url = $s3->url($fileName);

            Log::info("Foto berhasil diupload ke S3: {$url}");
            return $url;
        } catch (\Throwable $e) {

            Log::warning(" Gagal upload ke S3: {$e->getMessage()}. Fallback ke local.");

            /** @var \Illuminate\Filesystem\FilesystemAdapter $local */
            $local = Storage::disk('public');

            $localPath = 'photos/' . basename($photo);
            $local->put($localPath, file_get_contents($photo));

            $localUrl = $local->url($localPath);
            Log::info(" Foto disimpan di local: {$localUrl}");

            return $localUrl;
        }
    }




    private function saveToRedis($data)
    {
        try {
            if ($data && isset($data->nomor)) {
                Redis::set("emp_{$data->nomor}", json_encode($data));
            }
        } catch (\Throwable $e) {
            Log::warning("Redis tidak aktif: " . $e->getMessage());
        }
    }


    private function deleteFromRedis($nomor)
    {
        try {
            Redis::del("emp_{$nomor}");
        } catch (\Throwable $e) {
            Log::warning("Redis tidak aktif saat hapus: " . $e->getMessage());
        }
    }
}
