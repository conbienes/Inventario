<?php

namespace App\Http\Requests\BonoRegalo;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Cambio de la tarjeta equivocada en una venta (solo administradores del módulo). */
class CambiarTarjetaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('bono-regalo.admin');
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'numero_nueva' => preg_replace('/\D+/', '', (string) $this->input('numero_nueva')), // admite espacios o guiones
            'motivo' => trim((string) $this->input('motivo')),
        ]);
    }

    public function rules(): array
    {
        return [
            'tarjeta_anterior' => 'required|integer',
            'numero_nueva' => 'required|digits:16',
            'motivo' => 'required|string|min:5|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'tarjeta_anterior.required' => 'Selecciona la tarjeta que quedó mal registrada.',
            'numero_nueva.required' => 'Escribe el número de la tarjeta que realmente se entregó.',
            'numero_nueva.digits' => 'El número de la tarjeta nueva debe tener 16 dígitos.',
            'motivo.required' => 'Escribe el motivo del cambio.',
            'motivo.min' => 'El motivo es muy corto: explica brevemente qué pasó.',
        ];
    }
}
