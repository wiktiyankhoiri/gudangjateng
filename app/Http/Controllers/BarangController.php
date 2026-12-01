<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\Stok;
use App\Services\StokService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Barryvdh\DomPDF\Facade\Pdf;

class BarangController extends Controller
{
    public function __construct(
        protected StokService $stokService
    ) {}

    public function index(Request $request)
    {
        $keyword = trim($request->get('cari', ''));

        $query = Barang::query();

        if ($keyword !== '') {
            $search = str_replace(' ', '', strtoupper($keyword));
            $query->where(function ($q) use ($search) {
                $q->where(DB::raw("REPLACE(kode_barang, ' ', '')"), 'like', "%{$search}%")
                  ->orWhere(DB::raw("REPLACE(nama_barang, ' ', '')"), 'like', "%{$search}%");
            });
        }

        $barang = $query->orderBy('id', 'ASC')->paginate(50);

        $userRole = auth()->user()->role;

        if ($request->ajax()) {
            $html = view('masterdata.barang._table', compact('barang', 'userRole'))->render();
            return response()->json([
                'html' => $html,
                'cari' => $keyword,
            ]);
        }

        return view('masterdata.barang.index', [
            'title' => 'Data Barang',
            'barang' => $barang,
            'cari' => $keyword,
            'userRole' => $userRole,
        ]);
    }

    public function create()
    {
        $this->requireAdmin();
        return view('masterdata.barang.create', ['title' => 'Tambah Barang']);
    }

    public function store(Request $request)
    {
        $this->requireAdmin();

        $validated = $request->validate([
            'kode_barang' => 'required|min:3|unique:barang,kode_barang',
            'nama_barang' => 'required|min:3',
            'satuan' => 'required|uppercase|in:PCS,SET',
            'harga_gold' => 'nullable|numeric|min:0|max:9999999999999',
            'harga_grosir' => 'nullable|numeric|min:0|max:9999999999999',
            'harga_khusus' => 'nullable|numeric|min:0|max:9999999999999',
        ]);

        $validated['kode_barang'] = strtoupper(trim($validated['kode_barang']));
        $validated['nama_barang'] = strtoupper(trim($validated['nama_barang']));

        DB::beginTransaction();
        try {
            $barang = Barang::create($validated);

            Stok::create([
                'barang_id' => $barang->id,
                'stok_baik' => 0,
                'stok_rusak' => 0,
                'updated_at' => now(),
            ]);

            DB::commit();

            $this->writeAuditLog('create', $barang->id, 'Barang berhasil ditambahkan', [
                'kode_barang' => $barang->kode_barang,
                'nama_barang' => $barang->nama_barang,
            ]);

            return redirect()->route('masterdata.barang.index')->with('success', 'Data berhasil ditambahkan');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withInput()->with('error', $this->getSafeErrorMessage($e));
        }
    }

    public function edit(Barang $barang)
    {
        $this->requireAdmin();
        return view('masterdata.barang.edit', ['title' => 'Edit Barang', 'barang' => $barang]);
    }

    public function update(Request $request, Barang $barang)
    {
        $this->requireAdmin();

        $validated = $request->validate([
            'kode_barang' => 'required|min:3|unique:barang,kode_barang,' . $barang->id,
            'nama_barang' => 'required|min:3',
            'satuan' => 'required|uppercase|in:PCS,SET',
            'harga_gold' => 'nullable|numeric|min:0|max:9999999999999',
            'harga_grosir' => 'nullable|numeric|min:0|max:9999999999999',
            'harga_khusus' => 'nullable|numeric|min:0|max:9999999999999',
        ]);

        $validated['kode_barang'] = strtoupper(trim($validated['kode_barang']));
        $validated['nama_barang'] = strtoupper(trim($validated['nama_barang']));

        DB::beginTransaction();
        try {
            $barang->update($validated);

            DB::commit();

            $this->writeAuditLog('update', $barang->id, 'Barang berhasil diupdate', [
                'kode_barang' => $barang->kode_barang,
                'nama_barang' => $barang->nama_barang,
            ]);

            return redirect()->route('masterdata.barang.index')->with('success', 'Data berhasil diupdate');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withInput()->with('error', $this->getSafeErrorMessage($e));
        }
    }

    public function destroy(Barang $barang)
    {
        $this->requireAdmin();

        if ($this->barangMemilikiHistori($barang->id)) {
            return redirect()->route('masterdata.barang.index')->with('error', 'Barang tidak boleh dihapus karena sudah memiliki histori transaksi');
        }

        DB::beginTransaction();
        try {
            Stok::where('barang_id', $barang->id)->delete();
            $barang->delete();

            DB::commit();

            $this->writeAuditLog('delete', $barang->id, 'Barang berhasil dihapus', []);

            return redirect()->route('masterdata.barang.index')->with('success', 'Data berhasil dihapus');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->route('masterdata.barang.index')->with('error', $this->getSafeErrorMessage($e));
        }
    }

    protected function barangMemilikiHistori($id): bool
    {
        $tables = [
            'barang_masuk_detail',
            'barang_keluar_detail',
            'mutasi_detail',
            'penyesuaian_stok',
            'initialstok',
        ];

        foreach ($tables as $table) {
            $count = DB::table($table)->where('barang_id', $id)->count();
            if ($count > 0) {
                return true;
            }
        }

        return false;
    }

    protected function getPriceColumnsForRole(): array
    {
        $role = auth()->user()->role;

        if (in_array($role, ['super_admin', 'admin'])) {
            return ['harga_gold', 'harga_grosir', 'harga_khusus'];
        }

        if (in_array($role, ['manager', 'audit'])) {
            return ['harga_gold', 'harga_grosir'];
        }

        return ['harga_gold'];
    }

    public function template()
    {
        try {
            $priceCols = $this->getPriceColumnsForRole();

            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();

            $sheet->setCellValue('A1', 'kode_barang');
            $sheet->setCellValue('B1', 'nama_barang');
            $sheet->setCellValue('C1', 'satuan');

            $colIndex = 'D';
            $headers = ['harga_gold' => 'harga_gold', 'harga_grosir' => 'harga_grosir', 'harga_khusus' => 'harga_khusus'];
            foreach ($priceCols as $col) {
                $sheet->setCellValue($colIndex . '1', $headers[$col]);
                $colIndex++;
            }

            $lastCol = $colIndex === 'D' ? 'C' : chr(ord('C') + count($priceCols));
            foreach (range('A', $lastCol) as $column) {
                $sheet->getColumnDimension($column)->setAutoSize(true);
            }

            $writer = new Xlsx($spreadsheet);
            $filename = 'template_barang.xlsx';

            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment;filename="' . $filename . '"');
            header('Cache-Control: max-age=0');

            $writer->save('php://output');
            exit;
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $this->getSafeErrorMessage($e));
        }
    }

    public function import(Request $request)
    {
        $file = $request->file('file_excel');

        if (!$file->isValid()) {
            return redirect()->back()->with('error', 'File tidak valid');
        }

        // Batas ukuran file: 5MB
        if ($file->getSize() > 5 * 1024 * 1024) {
            return redirect()->back()->with('error', 'File maksimal 5MB');
        }

        // Validasi MIME type
        $allowedMimes = [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-excel',
        ];
        if (!in_array($file->getMimeType(), $allowedMimes)) {
            return redirect()->back()->with('error', 'Format file harus Excel (.xls/.xlsx)');
        }

        $extension = strtolower($file->extension());
        if (!in_array($extension, ['xls', 'xlsx'])) {
            return redirect()->back()->with('error', 'Format file harus xls atau xlsx');
        }

        try {
            $spreadsheet = IOFactory::load($file->getRealPath());
            $rows = $spreadsheet->getActiveSheet()->toArray(null, true, false);

            if (empty($rows)) {
                return redirect()->back()->with('error', 'Data excel kosong');
            }

            // Kolom ditentukan dari header, bukan dari posisi tetap.
            $headerRow = array_shift($rows);
            $columnMap = [];
            $allowedColumns = ['kode_barang', 'nama_barang', 'satuan', 'harga_gold', 'harga_grosir', 'harga_khusus'];

            foreach ($headerRow as $index => $header) {
                $key = strtolower(trim((string) $header));
                if (in_array($key, $allowedColumns, true)) {
                    $columnMap[$key] = $index;
                }
            }

            if (!isset($columnMap['kode_barang']) || !isset($columnMap['nama_barang'])) {
                return redirect()->back()->with('error', 'Header kode_barang dan nama_barang wajib ada. Gunakan file hasil export/template.');
            }

            if (empty($rows)) {
                return redirect()->back()->with('error', 'Tidak ada data untuk diimpor');
            }

            $priceColumns = ['harga_gold', 'harga_grosir', 'harga_khusus'];

            $inserted = 0;
            $updated = 0;
            $skipped = [];
            $rowNumber = 2;

            DB::beginTransaction();

            foreach ($rows as $row) {
                $getValue = function (string $key) use ($row, $columnMap) {
                    return isset($columnMap[$key]) ? ($row[$columnMap[$key]] ?? null) : null;
                };

                $kodeBarang = strtoupper(trim((string) $getValue('kode_barang')));
                $namaBarang = strtoupper(trim((string) $getValue('nama_barang')));
                $satuan = strtoupper(trim((string) $getValue('satuan')));

                if ($kodeBarang === '' && $namaBarang === '' && $satuan === '') {
                    $rowNumber++;
                    continue;
                }

                if ($kodeBarang === '' || $namaBarang === '') {
                    $skipped[] = "Row {$rowNumber} : kode dan nama barang kosong, dilewati";
                    $rowNumber++;
                    continue;
                }

                if ($satuan === '') {
                    $satuan = 'PCS';
                }

                if (!in_array($satuan, ['PCS', 'SET'])) {
                    $skipped[] = "Row {$rowNumber} : satuan '{$satuan}' tidak valid (hanya PCS/SET)";
                    $rowNumber++;
                    continue;
                }

                $data = [
                    'nama_barang' => $namaBarang,
                    'satuan' => $satuan,
                ];

                $invalidPrice = null;
                foreach ($priceColumns as $col) {
                    if (!array_key_exists($col, $columnMap)) {
                        continue;
                    }

                    $parsed = $this->parseHargaImport($getValue($col));
                    if ($parsed['status'] === 'invalid') {
                        $invalidPrice = $col;
                        break;
                    }

                    // blank -> null (kosongkan harga), 0 -> 0, angka -> integer
                    $data[$col] = $parsed['value'];
                }

                if ($invalidPrice !== null) {
                    $skipped[] = "Row {$rowNumber} : nilai {$invalidPrice} tidak valid, baris dilewati";
                    $rowNumber++;
                    continue;
                }

                $existing = Barang::where('kode_barang', $kodeBarang)->first();
                if ($existing) {
                    $existing->update($data);
                    $updated++;
                } else {
                    $skipped[] = "Row {$rowNumber} : kode [{$kodeBarang}] - {$namaBarang} tidak ditemukan. Buat barang dulu lewat form Tambah.";
                }

                $rowNumber++;
            }

            DB::commit();

            $details = [];
            if ($inserted > 0) $details[] = number_format($inserted) . ' data BARU ditambahkan';
            if ($updated > 0) $details[] = number_format($updated) . ' data yang SUDAH ADA diupdate';
            $msg = empty($details)
                ? 'Import selesai. Tidak ada data yang diupdate.'
                : 'Import selesai. ' . implode(', ', $details) . '.';

            $this->writeAuditLog('import', null, 'Import data barang', [
                'inserted' => $inserted,
                'updated' => $updated,
                'skipped' => $skipped,
            ]);

            $redirect = redirect()->route('masterdata.barang.index')->with('success', $msg);

            if (!empty($skipped)) {
                $summary = count($skipped) . ' baris dilewati karena:';
                $redirect->with('warning', array_merge([$summary], $skipped));
            }

            return $redirect;
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', $this->getSafeErrorMessage($e));
        }
    }

    protected function parseHargaImport(mixed $value): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return ['status' => 'blank', 'value' => null];
        }

        if (is_bool($value)) {
            return ['status' => 'invalid', 'value' => null];
        }

        // Sel numerik asli dari Excel (int/float) langsung dipakai.
        // String seperti "700.000" harus lewat parser pemisah ribuan di bawah.
        if (is_int($value) || is_float($value)) {
            $num = (int) $value;
            return ($num < 0 || $num > 9999999999999)
                ? ['status' => 'invalid', 'value' => null]
                : ['status' => 'ok', 'value' => $num];
        }

        // Buang simbol mata uang, spasi (termasuk NBSP), dan karakter selain digit/titik/koma.
        $text = str_replace(["\xC2\xA0", 'Rp', 'rp', 'RP'], '', (string) $value);
        $text = preg_replace('/[^0-9,.\-]/', '', $text);

        if ($text === '' || $text === '-' || !preg_match('/\d/', $text)) {
            return ['status' => 'invalid', 'value' => null];
        }

        $hasDot = str_contains($text, '.');
        $hasComma = str_contains($text, ',');

        if ($hasDot && $hasComma) {
            // Pemisah desimal adalah yang paling kanan.
            if (strrpos($text, ',') > strrpos($text, '.')) {
                // Format Indonesia: 1.234.567,89
                $text = str_replace(',', '.', str_replace('.', '', $text));
            } else {
                // Format internasional: 1,234,567.89
                $text = str_replace(',', '', $text);
            }
        } elseif ($hasDot) {
            // Titik saja: ribuan bila berpola grup 3 digit, selain itu dianggap desimal.
            if (preg_match('/^\d{1,3}(\.\d{3})+$/', $text)) {
                $text = str_replace('.', '', $text);
            }
        } elseif ($hasComma) {
            if (preg_match('/^\d{1,3}(,\d{3})+$/', $text)) {
                $text = str_replace(',', '', $text);
            } else {
                $text = str_replace(',', '.', $text);
            }
        }

        if (!is_numeric($text)) {
            return ['status' => 'invalid', 'value' => null];
        }

        $num = (int) $text;

        if ($num < 0 || $num > 9999999999999) {
            return ['status' => 'invalid', 'value' => null];
        }

        return ['status' => 'ok', 'value' => $num];
    }

    public function export()
    {
        try {
            $priceCols = $this->getPriceColumnsForRole();
            $labelMap = ['harga_gold' => 'harga_gold', 'harga_grosir' => 'harga_grosir', 'harga_khusus' => 'harga_khusus'];

            $barang = Barang::orderBy('id', 'ASC')->get();

            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();

            $sheet->setCellValue('A1', 'kode_barang');
            $sheet->setCellValue('B1', 'nama_barang');
            $sheet->setCellValue('C1', 'satuan');

            $colIndex = 'D';
            foreach ($priceCols as $col) {
                $sheet->setCellValue($colIndex . '1', $labelMap[$col]);
                $colIndex++;
            }

            $headerRange = 'A1:' . ($colIndex === 'D' ? 'C' : chr(ord('C') + count($priceCols))) . '1';
            $sheet->getStyle($headerRange)->getFont()->setBold(true);

            $row = 2;
            foreach ($barang as $b) {
                $sheet->setCellValue('A' . $row, $b->kode_barang);
                $sheet->setCellValue('B' . $row, $b->nama_barang);
                $sheet->setCellValue('C' . $row, strtoupper($b->satuan));

                $ci = 'D';
                foreach ($priceCols as $col) {
                    $sheet->setCellValue($ci . $row, $b->{$col} ?? '');
                    $ci++;
                }
                $row++;
            }

            $lastColForSize = $colIndex === 'D' ? 'C' : chr(ord('C') + count($priceCols));
            foreach (range('A', $lastColForSize) as $column) {
                $sheet->getColumnDimension($column)->setAutoSize(true);
            }

            $sheet->freezePane('A2');

            $writer = new Xlsx($spreadsheet);
            $filename = 'barang_' . date('Ymd_His') . '.xlsx';

            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment;filename="' . $filename . '"');
            header('Cache-Control: max-age=0');

            $writer->save('php://output');
            exit;
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $this->getSafeErrorMessage($e));
        }
    }

    public function exportPdf()
    {
        try {
            $priceCols = $this->getPriceColumnsForRole();
            $labelMap = ['harga_gold' => 'Harga Gold', 'harga_grosir' => 'Harga Grosir', 'harga_khusus' => 'Harga Khusus'];

            $barang = Barang::orderBy('id', 'ASC')->get();
            $userRole = auth()->user()->role;

            $pdf = Pdf::loadView('masterdata.barang.pdf', compact('barang', 'priceCols', 'labelMap', 'userRole'));
            $pdf->setPaper('A4', 'landscape');

            return $pdf->download('barang_' . date('Ymd_His') . '.pdf');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $this->getSafeErrorMessage($e));
        }
    }
}
