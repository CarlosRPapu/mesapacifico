{{--
    Mensaje de error inline para un campo. Imprime TODOS los mensajes de $errors->get($field)
    pegados a la casilla, en rojo, con role="alert" y un id estable para aria-describedby.
    Uso: @include('partials.field-error', ['field' => 'email'])
    Uso con id personalizado (varios formularios con el mismo name en una página):
         @include('partials.field-error', ['field' => 'pin', 'id' => 'pin-error-general'])
    El <input> correspondiente debe llevar la clase is-invalid y aria-describedby="{{ id }}".
--}}
@php($fieldMessages = isset($errors) ? $errors->get($field) : [])
@php($errorId = $id ?? ($field.'-error'))
@if (! empty($fieldMessages))
    <span id="{{ $errorId }}" class="field-error" role="alert">{{ implode(' · ', $fieldMessages) }}</span>
@endif
