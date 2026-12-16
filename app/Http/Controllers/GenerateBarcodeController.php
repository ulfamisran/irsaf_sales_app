<?php

namespace App\Http\Controllers;

use App\Models\BarcodeLabelTemplate;
use App\Models\SerialBarcodePrintBatch;
use App\Models\SerialBarcodePrintLog;
use App\Models\SerialBarcodeTemp;
use App\Services\GenerateBarcodeService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class GenerateBarcodeController extends Controller
{
    public function __construct(
        private GenerateBarcodeService $service
    ) {}

    public function index(Request $request): View
    {
        $query = SerialBarcodeTemp::query()
            ->with('creator')
            ->where('status', '!=', SerialBarcodeTemp::STATUS_CANCELLED)
            ->orderByDesc('id');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where('serial_number', 'like', '%'.$search.'%');
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->status);
        }

        $temps = $query->paginate(30)->withQueryString();
        $templates = BarcodeLabelTemplate::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return view('generate-barcodes.index', compact('temps', 'templates'));
    }

    public function create(): View
    {
        return view('generate-barcodes.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'serial_numbers' => ['required', 'string'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $lines = preg_split('/[\r\n,;]+/', (string) $validated['serial_numbers']) ?: [];

        try {
            $result = $this->service->addSerials($lines, $request->user(), $validated['notes'] ?? null);
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        $msg = __('Berhasil menambah :count SN ke antrian barcode.', ['count' => $result['created']]);
        if ($result['skipped'] !== []) {
            $msg .= ' '.__('Dilewati: :list', [
                'list' => implode(', ', array_slice($result['skipped'], 0, 8)),
            ]);
        }

        return redirect()->route('generate-barcodes.index')->with('success', $msg);
    }

    public function cancel(SerialBarcodeTemp $temp): RedirectResponse
    {
        try {
            $this->service->cancelTemp($temp);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }

        return back()->with('success', __('SN dihapus dari antrian barcode.'));
    }

    public function printForm(Request $request): View|RedirectResponse
    {
        $ids = collect(explode(',', (string) $request->query('ids', '')))
            ->map(fn ($v) => (int) trim($v))
            ->filter(fn ($v) => $v > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty() && $request->filled('temp_ids')) {
            $ids = collect((array) $request->input('temp_ids'))->map(fn ($v) => (int) $v)->filter()->unique()->values();
        }

        $temps = SerialBarcodeTemp::query()
            ->whereIn('id', $ids->all())
            ->whereIn('status', [SerialBarcodeTemp::STATUS_DRAFT, SerialBarcodeTemp::STATUS_PRINTED])
            ->orderBy('id')
            ->get();

        if ($temps->isEmpty()) {
            return redirect()->route('generate-barcodes.index')
                ->with('error', __('Pilih SN yang akan dicetak dari daftar antrian.'));
        }

        $templates = BarcodeLabelTemplate::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();

        return view('generate-barcodes.print', compact('temps', 'templates'));
    }

    public function print(Request $request)
    {
        $validated = $request->validate([
            'temp_ids' => ['required', 'array', 'min:1'],
            'temp_ids.*' => ['integer', 'exists:serial_barcode_temps,id'],
            'template_id' => ['required', 'integer', 'exists:barcode_label_templates,id'],
            'duplicates' => ['required', 'integer', 'min:1', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->service->printLabels(
                $validated['temp_ids'],
                (int) $validated['template_id'],
                (int) $validated['duplicates'],
                $request->user(),
                $validated['notes'] ?? null
            );
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        $items = $this->service->buildPrintPayload($result['labels']);
        $template = $result['template'];
        $batch = $result['batch'];

        $widthPt = ((float) $template->width_mm) * 2.83465;
        $heightPt = ((float) $template->height_mm) * 2.83465;

        $pdf = Pdf::loadView('generate-barcodes.pdf-labels', compact('items', 'template', 'batch'))
            ->setPaper([0, 0, $widthPt, $heightPt], 'portrait');

        return $pdf->stream('barcode-'.$batch->batch_code.'.pdf');
    }

    public function history(Request $request): View
    {
        $query = SerialBarcodePrintLog::query()
            ->with(['batch', 'template', 'printer'])
            ->orderByDesc('printed_at')
            ->orderByDesc('id');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('serial_number', 'like', '%'.$search.'%')
                    ->orWhereHas('batch', fn ($b) => $b->where('batch_code', 'like', '%'.$search.'%'));
            });
        }

        $logs = $query->paginate(40)->withQueryString();

        $summary = SerialBarcodePrintLog::query()
            ->selectRaw('serial_number, SUM(copies) as total_copies, COUNT(*) as print_jobs, MAX(printed_at) as last_printed_at')
            ->when($request->filled('search'), function ($q) use ($request) {
                $q->where('serial_number', 'like', '%'.trim((string) $request->search).'%');
            })
            ->groupBy('serial_number')
            ->orderByDesc('last_printed_at')
            ->limit(50)
            ->get();

        return view('generate-barcodes.history', compact('logs', 'summary'));
    }

    public function templates(): View
    {
        $templates = BarcodeLabelTemplate::query()->orderByDesc('is_default')->orderBy('name')->get();

        return view('generate-barcodes.templates', compact('templates'));
    }

    public function storeTemplate(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'width_mm' => ['required', 'numeric', 'min:10', 'max:300'],
            'height_mm' => ['required', 'numeric', 'min:10', 'max:300'],
            'is_active' => ['nullable', 'boolean'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        try {
            $this->service->saveTemplate([
                'name' => $validated['name'],
                'width_mm' => $validated['width_mm'],
                'height_mm' => $validated['height_mm'],
                'is_active' => $request->boolean('is_active', true),
                'is_default' => $request->boolean('is_default'),
            ]);
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        return back()->with('success', __('Template label berhasil disimpan.'));
    }

    public function updateTemplate(Request $request, BarcodeLabelTemplate $template): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'width_mm' => ['required', 'numeric', 'min:10', 'max:300'],
            'height_mm' => ['required', 'numeric', 'min:10', 'max:300'],
            'is_active' => ['nullable', 'boolean'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        try {
            $this->service->saveTemplate([
                'name' => $validated['name'],
                'width_mm' => $validated['width_mm'],
                'height_mm' => $validated['height_mm'],
                'is_active' => $request->boolean('is_active', true),
                'is_default' => $request->boolean('is_default'),
            ], $template);
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        return back()->with('success', __('Template label diperbarui.'));
    }
}
