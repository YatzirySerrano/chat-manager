<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Controllers\ControlDesk\ControlDeskController;
use App\Services\ControlDesk\ControlDeskDetail;
use App\Services\ControlDesk\ControlDeskFilters;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Period and filters of the Mesa de Control endpoints of the integration
 * API (the same as the web boards), plus the figure and the cursor of
 * /control-desk/requests. The token was already authenticated and
 * authorized by the route middleware.
 */
class ControlDeskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...ControlDeskFilters::rules(),
            'metric' => ['nullable', 'string', 'max:20'],
            'cursor' => ['nullable', 'string', 'max:1024'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('integrations.pagination.max', 100)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ControlDeskFilters::attributes();
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $metric = $this->input('metric');

            if ($metric !== null && (! is_string($metric) || ! ControlDeskDetail::validMetric($metric))) {
                $validator->errors()->add('metric', 'La cifra solicitada no existe.');
            }

            try {
                ControlDeskController::ensureRange($this->all());
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    $validator->errors()->add($field, $messages[0]);
                }
            }
        });
    }

    public function limit(): int
    {
        return (int) ($this->validated('limit') ?? config('integrations.pagination.default', 25));
    }
}
