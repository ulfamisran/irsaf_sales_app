<?php

namespace App\Http\Requests;

use App\Support\Rupiah;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class ServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeMoneyInputs();

        $user = $this->user();
        if (! $user || $user->isSuperAdminOrAdminPusat()) {
            return;
        }

        if ($this->routeIs('services.store')) {
            $this->merge([
                'entry_date' => Carbon::now('Asia/Makassar')->toDateString(),
            ]);
        } elseif ($this->routeIs('services.update')) {
            $service = $this->route('service');
            $this->merge([
                'entry_date' => $service?->entry_date?->toDateString()
                    ?? Carbon::now('Asia/Makassar')->toDateString(),
            ]);
        }
    }

    private function normalizeMoneyInputs(): void
    {
        $merge = [];

        foreach (['service_fee', 'service_cost'] as $field) {
            if ($this->exists($field)) {
                $merge[$field] = Rupiah::parse($this->input($field));
            }
        }

        $payments = $this->input('payments');
        if (is_array($payments)) {
            foreach ($payments as $i => $payment) {
                if (is_array($payment) && array_key_exists('amount', $payment)) {
                    $payments[$i]['amount'] = Rupiah::parse($payment['amount']);
                }
            }
            $merge['payments'] = $payments;
        }

        $materials = $this->input('materials');
        if (is_array($materials)) {
            foreach ($materials as $i => $material) {
                if (is_array($material) && array_key_exists('price', $material)) {
                    $materials[$i]['price'] = Rupiah::parse($material['price']);
                }
            }
            $merge['materials'] = $materials;
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    public function rules(): array
    {
        $isRelease = false;
        $isStore = $this->routeIs('services.store');
        $locationType = $this->input('location_type', 'branch');
        if ($this->routeIs('services.store')) {
            $isRelease = $this->input('status', 'open') === 'release';
        } elseif ($this->routeIs('services.update')) {
            $isRelease = (bool) $this->input('mark_release');
        }

        return [
            'status' => [$this->routeIs('services.store') ? 'required' : 'nullable', 'in:open,release'],
            'mark_release' => ['nullable', 'boolean'],
            'location_type' => [$isStore ? 'required' : 'nullable', 'in:branch,warehouse'],
            'branch_id' => [
                Rule::requiredIf(fn () => $isStore && $locationType === 'branch'),
                'nullable',
                'exists:branches,id',
            ],
            'warehouse_id' => [
                Rule::requiredIf(fn () => $isStore && $locationType === 'warehouse'),
                'nullable',
                'exists:warehouses,id',
            ],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'customer_new_name' => ['nullable', 'string', 'max:255', 'required_without:customer_id'],
            'customer_new_phone' => ['nullable', 'string', 'max:30'],
            'customer_new_address' => ['nullable', 'string'],

            'laptop_type' => ['required', 'string', 'max:100'],
            'laptop_detail' => ['nullable', 'string'],
            'damage_description' => ['nullable', 'string'],
            'service_cost' => ['nullable', 'numeric', 'min:0'],
            'service_fee' => [$isRelease ? 'required' : 'nullable', 'numeric', 'min:0'],
            'entry_date' => ['required', 'date'],
            'description' => ['nullable', 'string'],

            'payments' => array_filter([$isRelease ? 'required' : 'nullable', 'array', $isRelease ? 'min:1' : null]),
            'payments.*.payment_method_id' => array_filter(['nullable', 'exists:payment_methods,id', $isRelease ? 'required' : null]),
            'payments.*.amount' => array_filter(['nullable', 'numeric', $isRelease ? 'min:0.01' : 'min:0', $isRelease ? 'required' : null]),
            'payments.*.notes' => ['nullable', 'string'],

            'materials' => ['nullable', 'array'],
            'materials.*.product_id' => ['nullable', 'exists:products,id'],
            'materials.*.name' => ['nullable', 'string', 'max:150'],
            'materials.*.quantity' => ['nullable', 'integer', 'min:1', 'required_with:materials.*.product_id'],
            'materials.*.serial_numbers' => ['nullable', 'array'],
            'materials.*.serial_numbers.*' => ['nullable', 'string', 'max:191'],
            'materials.*.price' => ['nullable', 'numeric', 'min:0', 'required_with:materials.*.product_id'],
            'materials.*.notes' => ['nullable', 'string'],
        ];
    }
}
