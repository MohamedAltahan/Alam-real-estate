<?php

namespace App\Http\Requests;

class UpdateClientRequest extends ClientFormRequest
{
    /** عميله فقط ما لم يملك «تعديل كل العملاء» — قبل رسائل التحقق */
    public function authorize(): bool
    {
        return $this->user()?->can('manage-client', $this->route('client')) ?? false;
    }
}
