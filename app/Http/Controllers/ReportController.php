<?php

namespace App\Http\Controllers;

use App\Models\DetailNota;
use App\Models\Faktur;
use App\Models\Nota;
use App\Models\StokMovement;
use App\Services\ReportPdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    private const REPORTS = [
        'penjualan' => 'Penjualan',
        'pembelian' => 'Pembelian',
        'stok_masuk' => 'Stok masuk',
        'stok_keluar' => 'Stok keluar',
        'pergerakan' => 'Riwayat pergerakan stok',
    ];

    public function index(Request $request)
    {
        [$type, $start, $end] = $this->validatedFilters($request);
        $report = $this->reportData($type, $start, $end);
        $rows = (clone $report['query'])->paginate(25)->withQueryString();

        return view('reports.index', [
            'reportType' => $type,
            'reportOptions' => self::REPORTS,
            'startDate' => $start,
            'endDate' => $end,
            'periodLabel' => $start->locale('id')->translatedFormat('d F Y')
                .' - '
                .$end->locale('id')->translatedFormat('d F Y'),
            'report' => $report,
            'rows' => $rows,
        ]);
    }

    public function export(Request $request, string $format, ReportPdf $pdf)
    {
        [$type, $start, $end] = $this->validatedFilters($request);
        $report = $this->reportData($type, $start, $end);
        $filename = 'laporan-'.$type.'-'.$start->toDateString().'-'.$end->toDateString();
        $headings = $report['headings'];

        if ($format === 'excel') {
            $summaryRows = $this->summaryRows($type, $report['summary']);
            $period = $start->toDateString().' - '.$end->toDateString();

            return response()->streamDownload(function () use ($report, $headings, $type, $summaryRows, $period): void {
                $output = fopen('php://output', 'w');
                if ($output === false) {
                    throw new \RuntimeException('Tidak dapat membuka aliran ekspor laporan.');
                }

                fwrite($output, "\xEF\xBB\xBF");
                fputcsv($output, ['Laporan', $report['title']], ';', '"', '\\');
                fputcsv($output, ['Periode', $period], ';', '"', '\\');
                foreach ($summaryRows as $summaryRow) {
                    fputcsv($output, $summaryRow, ';', '"', '\\');
                }
                fputcsv($output, [], ';', '"', '\\');
                fputcsv($output, $headings, ';', '"', '\\');

                foreach ($this->exportRows($type, $report['query']) as $row) {
                    fputcsv($output, $this->safeCsvRow($row), ';', '"', '\\');
                }

                fclose($output);
            }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $pdfRows = $this->exportRows($type, $report['query']);
        $period = $start->locale('id')->translatedFormat('d F Y')
            .' - '
            .$end->locale('id')->translatedFormat('d F Y');

        return response($pdf->render(
            'Laporan '.$report['title'],
            $period,
            $headings,
            $pdfRows,
            $this->summaryRows($type, $report['summary']),
        ), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.pdf"',
        ]);
    }

    private function validatedFilters(Request $request): array
    {
        $validated = $request->validate([
            'jenis' => ['nullable', 'string', Rule::in(array_keys(self::REPORTS))],
            'tanggal_mulai' => [
                'nullable',
                'date_format:Y-m-d',
                'before_or_equal:today',
                'required_with:tanggal_selesai',
                'before_or_equal:tanggal_selesai',
            ],
            'tanggal_selesai' => [
                'nullable',
                'date_format:Y-m-d',
                'before_or_equal:today',
                'after_or_equal:tanggal_mulai',
                'required_with:tanggal_mulai',
            ],
        ]);

        $end = isset($validated['tanggal_selesai'])
            ? Carbon::createFromFormat('Y-m-d', $validated['tanggal_selesai'])->endOfDay()
            : now()->endOfDay();
        $start = isset($validated['tanggal_mulai'])
            ? Carbon::createFromFormat('Y-m-d', $validated['tanggal_mulai'])->startOfDay()
            : $end->copy()->subDays(29)->startOfDay();

        return [$validated['jenis'] ?? 'penjualan', $start, $end];
    }

    private function reportData(string $type, Carbon $start, Carbon $end): array
    {
        if ($type === 'penjualan') {
            $query = Nota::query()
                ->whereBetween('tanggal_nota', [$start->toDateString(), $end->toDateString()])
                ->with('customer:id_customer,nama_customer')
                ->withSum('detailNota as jumlah_barang', 'banyaknya')
                ->orderByDesc('tanggal_nota')
                ->orderByDesc('id_nota');

            $summary = [
                'total' => (float) (clone $query)->sum('total_jumlah_nota'),
                'transaksi' => (int) (clone $query)->count(),
                'kuantitas' => (int) DetailNota::query()
                    ->whereHas('nota', fn (Builder $notes) => $notes->whereBetween(
                        'tanggal_nota',
                        [$start->toDateString(), $end->toDateString()],
                    ))
                    ->sum('banyaknya'),
            ];
            $products = DetailNota::query()
                ->whereNotNull('detail_nota.id_barang')
                ->whereHas('nota', fn (Builder $notes) => $notes->whereBetween(
                    'tanggal_nota',
                    [$start->toDateString(), $end->toDateString()],
                ))
                ->join('nota', 'nota.id_nota', '=', 'detail_nota.id_nota')
                ->leftJoin('barang', 'barang.id_barang', '=', 'detail_nota.id_barang')
                ->whereNull('nota.deleted_at')
                ->select('detail_nota.id_barang')
                ->selectRaw('COALESCE(barang.nama_barang, detail_nota.id_barang) as nama_barang')
                ->selectRaw('SUM(detail_nota.banyaknya) as jumlah_terjual')
                ->selectRaw('SUM(detail_nota.subtotal_nota) as nilai_penjualan')
                ->groupBy('detail_nota.id_barang', 'barang.nama_barang');

            return [
                'title' => self::REPORTS[$type],
                'query' => $query,
                'summary' => $summary,
                'products' => (clone $products)->orderByDesc('jumlah_terjual')->orderBy('nama_barang')->limit(5)->get(),
                'lowestProducts' => (clone $products)->orderBy('jumlah_terjual')->orderBy('nama_barang')->limit(5)->get(),
                'headings' => ['ID Nota', 'Tanggal', 'Customer', 'Jumlah barang', 'Total penjualan'],
            ];
        }

        if ($type === 'pembelian') {
            $query = Faktur::query()
                ->where('status', 'confirmed')
                ->whereBetween('tanggal_faktur', [$start->toDateString(), $end->toDateString()])
                ->with('supplier:id_supplier,nama_supplier')
                ->withSum('detailFaktur as jumlah_barang', 'quantity')
                ->orderByDesc('tanggal_faktur')
                ->orderByDesc('id_faktur');

            return [
                'title' => self::REPORTS[$type],
                'query' => $query,
                'summary' => [
                    'total' => (float) (clone $query)->sum('total_jumlah_faktur'),
                    'transaksi' => (int) (clone $query)->count(),
                    'kuantitas' => (int) DB::table('detail_faktur')
                        ->join('faktur', 'faktur.id_faktur', '=', 'detail_faktur.id_faktur')
                        ->whereNull('detail_faktur.deleted_at')
                        ->whereNull('faktur.deleted_at')
                        ->where('faktur.status', 'confirmed')
                        ->whereBetween('faktur.tanggal_faktur', [$start->toDateString(), $end->toDateString()])
                        ->sum('detail_faktur.quantity'),
                ],
                'products' => collect(),
                'lowestProducts' => collect(),
                'headings' => ['ID Faktur', 'No. Faktur', 'Tanggal', 'Supplier', 'Jumlah barang', 'Total pembelian'],
            ];
        }

        $query = StokMovement::query()
            ->whereBetween('created_at', [$start, $end])
            ->with('barang:id_barang,nama_barang')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($type === 'stok_masuk') {
            $query->where(function (Builder $movements): void {
                $movements->where('jenis', 'masuk')
                    ->orWhere(function (Builder $adjustments): void {
                        $adjustments->where('jenis', 'penyesuaian')
                            ->whereColumn('stok_sesudah', '>', 'stok_sebelum');
                    });
            });
        } elseif ($type === 'stok_keluar') {
            $query->where(function (Builder $movements): void {
                $movements->where('jenis', 'keluar')
                    ->orWhere(function (Builder $adjustments): void {
                        $adjustments->where('jenis', 'penyesuaian')
                            ->whereColumn('stok_sesudah', '<', 'stok_sebelum');
                    });
            });
        }

        $allMovements = StokMovement::query()->whereBetween('created_at', [$start, $end]);
        $summary = (clone $allMovements)
            ->selectRaw("COALESCE(SUM(CASE WHEN jenis = 'masuk' THEN jumlah WHEN jenis = 'penyesuaian' AND stok_sesudah > stok_sebelum THEN stok_sesudah - stok_sebelum ELSE 0 END), 0) as total_masuk")
            ->selectRaw("COALESCE(SUM(CASE WHEN jenis = 'keluar' THEN jumlah WHEN jenis = 'penyesuaian' AND stok_sesudah < stok_sebelum THEN stok_sebelum - stok_sesudah ELSE 0 END), 0) as total_keluar")
            ->first();

        return [
            'title' => self::REPORTS[$type],
            'query' => $query,
            'summary' => [
                'masuk' => (int) $summary->total_masuk,
                'keluar' => (int) $summary->total_keluar,
                'pergerakan' => (int) (clone $query)->count(),
            ],
            'products' => collect(),
            'lowestProducts' => collect(),
            'headings' => ['Waktu', 'Barang', 'Jenis', 'Jumlah perubahan', 'Stok sebelum', 'Stok sesudah', 'Keterangan'],
        ];
    }

    private function exportRows(string $type, Builder $query): iterable
    {
        foreach ($query->lazy(500) as $row) {
            if ($type === 'penjualan') {
                yield [
                    $row->id_nota,
                    $row->tanggal_nota,
                    $row->customer?->nama_customer ?? '-',
                    (int) ($row->jumlah_barang ?? 0),
                    (float) $row->total_jumlah_nota,
                ];

                continue;
            }

            if ($type === 'pembelian') {
                yield [
                    $row->id_faktur,
                    $row->no_faktur,
                    $row->tanggal_faktur,
                    $row->supplier?->nama_supplier ?? '-',
                    (int) ($row->jumlah_barang ?? 0),
                    (float) $row->total_jumlah_faktur,
                ];

                continue;
            }

            $jumlah = $row->jenis === 'penyesuaian'
                ? (int) $row->stok_sesudah - (int) $row->stok_sebelum
                : ($row->jenis === 'keluar' ? -(int) $row->jumlah : (int) $row->jumlah);
            $keterangan = $row->dibalik_dari_id
                ? 'Pembalikan #'.$row->dibalik_dari_id.': '.$row->keterangan
                : ($row->keterangan ?? '-');

            yield [
                $row->created_at,
                $row->barang?->nama_barang ?? $row->id_barang,
                ucfirst($row->jenis),
                $jumlah,
                (int) $row->stok_sebelum,
                (int) $row->stok_sesudah,
                $keterangan,
            ];
        }
    }

    private function summaryRows(string $type, array $summary): array
    {
        if ($type === 'penjualan') {
            return [
                ['Total penjualan', 'Rp '.number_format($summary['total'], 0, ',', '.')],
                ['Nota aktif', number_format($summary['transaksi'], 0, ',', '.')],
                ['Barang terjual', number_format($summary['kuantitas'], 0, ',', '.')],
            ];
        }

        if ($type === 'pembelian') {
            return [
                ['Total pembelian', 'Rp '.number_format($summary['total'], 0, ',', '.')],
                ['Faktur aktif', number_format($summary['transaksi'], 0, ',', '.')],
                ['Barang dibeli', number_format($summary['kuantitas'], 0, ',', '.')],
            ];
        }

        if ($type === 'stok_masuk') {
            return [
                ['Total stok masuk', number_format($summary['masuk'], 0, ',', '.').' unit'],
                ['Catatan stok masuk', number_format($summary['pergerakan'], 0, ',', '.')],
            ];
        }

        if ($type === 'stok_keluar') {
            return [
                ['Total stok keluar', number_format($summary['keluar'], 0, ',', '.').' unit'],
                ['Catatan stok keluar', number_format($summary['pergerakan'], 0, ',', '.')],
            ];
        }

        return [
            ['Total stok masuk', number_format($summary['masuk'], 0, ',', '.').' unit'],
            ['Total stok keluar', number_format($summary['keluar'], 0, ',', '.').' unit'],
            ['Catatan pergerakan', number_format($summary['pergerakan'], 0, ',', '.')],
        ];
    }

    private function safeCsvRow(array $row): array
    {
        return array_map(static function ($value) {
            if (! is_string($value)) {
                return $value;
            }

            return preg_match('/^[\x00-\x20]*[=+\-@]/', $value) === 1
                ? "'".$value
                : $value;
        }, $row);
    }
}
