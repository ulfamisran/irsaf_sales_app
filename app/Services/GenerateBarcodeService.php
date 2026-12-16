<?php

namespace App\Services;

use App\Models\BarcodeLabelTemplate;
use App\Models\ProductUnit;
use App\Models\SerialBarcodePrintBatch;
use App\Models\SerialBarcodePrintLog;
use App\Models\SerialBarcodeTemp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Picqer\Barcode\BarcodeGeneratorPNG;

class GenerateBarcodeService
{
    /**
     * @param  list<string>  $serials
     * @return array{created: int, skipped: list<string>}
     */
    public function addSerials(array $serials, User $user, ?string $notes = null): array
    {
        $normalized = [];
        foreach ($serials as $raw) {
            $sn = strtoupper(trim((string) $raw));
            if ($sn === '') {
                continue;
            }
            $normalized[$sn] = $sn;
        }

        if ($normalized === []) {
            throw ValidationException::withMessages([
                'serial_numbers' => __('Isi minimal satu nomor serial.'),
            ]);
        }

        $skipped = [];
        $created = 0;
        $notes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;

        DB::transaction(function () use ($normalized, $user, $notes, &$skipped, &$created) {
            foreach ($normalized as $sn) {
                if (ProductUnit::query()->where('serial_number', $sn)->exists()) {
                    $skipped[] = $sn.' (sudah ada di unit)';
                    continue;
                }
                if (SerialBarcodeTemp::query()->where('serial_number', $sn)->where('status', '!=', SerialBarcodeTemp::STATUS_CANCELLED)->exists()) {
                    $skipped[] = $sn.' (sudah di antrian barcode)';
                    continue;
                }

                SerialBarcodeTemp::query()->create([
                    'serial_number' => $sn,
                    'status' => SerialBarcodeTemp::STATUS_DRAFT,
                    'print_count' => 0,
                    'created_by' => $user->id,
                    'notes' => $notes,
                ]);
                $created++;
            }
        });

        if ($created === 0) {
            throw ValidationException::withMessages([
                'serial_numbers' => __('Tidak ada SN baru yang ditambahkan. ').implode('; ', array_slice($skipped, 0, 5)),
            ]);
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    public function cancelTemp(SerialBarcodeTemp $temp): void
    {
        if ($temp->status === SerialBarcodeTemp::STATUS_REGISTERED) {
            throw ValidationException::withMessages([
                'temp' => __('SN sudah terdaftar sebagai unit, tidak dapat dibatalkan dari antrian.'),
            ]);
        }

        $temp->update(['status' => SerialBarcodeTemp::STATUS_CANCELLED]);
    }

    /**
     * @param  list<int>  $tempIds
     * @return array{batch: SerialBarcodePrintBatch, labels: list<string>, template: BarcodeLabelTemplate}
     */
    public function printLabels(array $tempIds, int $templateId, int $duplicates, User $user, ?string $notes = null): array
    {
        $duplicates = max(1, min(50, $duplicates));
        $tempIds = array_values(array_unique(array_map('intval', $tempIds)));
        if ($tempIds === []) {
            throw ValidationException::withMessages([
                'temp_ids' => __('Pilih minimal satu SN untuk dicetak.'),
            ]);
        }

        $template = BarcodeLabelTemplate::query()
            ->whereKey($templateId)
            ->where('is_active', true)
            ->first();
        if (! $template) {
            throw ValidationException::withMessages([
                'template_id' => __('Template label tidak valid.'),
            ]);
        }

        return DB::transaction(function () use ($tempIds, $template, $duplicates, $user, $notes) {
            $temps = SerialBarcodeTemp::query()
                ->whereIn('id', $tempIds)
                ->whereIn('status', [SerialBarcodeTemp::STATUS_DRAFT, SerialBarcodeTemp::STATUS_PRINTED])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($temps->isEmpty()) {
                throw ValidationException::withMessages([
                    'temp_ids' => __('SN terpilih tidak tersedia untuk dicetak.'),
                ]);
            }

            $now = now();
            $batch = SerialBarcodePrintBatch::query()->create([
                'batch_code' => 'BC-'.$now->format('YmdHis').'-'.Str::upper(Str::random(4)),
                'template_id' => $template->id,
                'duplicates' => $duplicates,
                'serial_count' => $temps->count(),
                'label_count' => $temps->count() * $duplicates,
                'printed_by' => $user->id,
                'printed_at' => $now,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
            ]);

            $labels = [];
            foreach ($temps as $temp) {
                SerialBarcodePrintLog::query()->create([
                    'batch_id' => $batch->id,
                    'temp_id' => $temp->id,
                    'serial_number' => $temp->serial_number,
                    'copies' => $duplicates,
                    'template_id' => $template->id,
                    'printed_by' => $user->id,
                    'printed_at' => $now,
                ]);

                $temp->update([
                    'status' => SerialBarcodeTemp::STATUS_PRINTED,
                    'print_count' => (int) $temp->print_count + $duplicates,
                    'last_printed_at' => $now,
                ]);

                for ($i = 0; $i < $duplicates; $i++) {
                    $labels[] = $temp->serial_number;
                }
            }

            return [
                'batch' => $batch->fresh(['template', 'printer']),
                'labels' => $labels,
                'template' => $template,
            ];
        });
    }

    public function barcodePngBase64(string $serial): string
    {
        $generator = new BarcodeGeneratorPNG;
        $png = $generator->getBarcode($serial, $generator::TYPE_CODE_128, 2, 60);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    /**
     * @param  list<string>  $labels
     * @return list<array{serial: string, barcode: string}>
     */
    public function buildPrintPayload(array $labels): array
    {
        $out = [];
        foreach ($labels as $serial) {
            $out[] = [
                'serial' => $serial,
                'barcode' => $this->barcodePngBase64($serial),
            ];
        }

        return $out;
    }

    public function saveTemplate(array $data, ?BarcodeLabelTemplate $template = null): BarcodeLabelTemplate
    {
        $name = trim((string) ($data['name'] ?? ''));
        $width = round((float) ($data['width_mm'] ?? 0), 2);
        $height = round((float) ($data['height_mm'] ?? 0), 2);
        $isActive = (bool) ($data['is_active'] ?? true);
        $isDefault = (bool) ($data['is_default'] ?? false);

        if ($name === '' || $width < 10 || $height < 10) {
            throw ValidationException::withMessages([
                'name' => __('Nama dan ukuran label (min 10 mm) wajib diisi.'),
            ]);
        }

        return DB::transaction(function () use ($template, $name, $width, $height, $isActive, $isDefault) {
            if ($isDefault) {
                BarcodeLabelTemplate::query()->update(['is_default' => false]);
            }

            if ($template) {
                $template->update([
                    'name' => $name,
                    'width_mm' => $width,
                    'height_mm' => $height,
                    'is_active' => $isActive,
                    'is_default' => $isDefault || $template->is_default,
                ]);

                return $template->fresh();
            }

            return BarcodeLabelTemplate::query()->create([
                'name' => $name,
                'width_mm' => $width,
                'height_mm' => $height,
                'is_active' => $isActive,
                'is_default' => $isDefault,
            ]);
        });
    }
}
