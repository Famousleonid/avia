@props([
    'text' => 'Text',
    'href' => null,
    'route' => null,
    'action' => null,
    'color' => 'outline-success', // outline-success, outline-primary, outline-danger, outline-warning, outline-info
    'size' => 'portrait', // portrait (60x80), landscape (80x60), landscape-compact (80x30)
    'ariaLabel' => null,
    'customColors' => null, // ['fold' => '#198754', 'stroke' => '#198754', 'text' => '#0f5132', 'paper' => '#f5f5f5']
    'viewBox' => '200 270', // для portrait: '200 270', для landscape: '270 200'
    'width' => null,
    'fontSize' => null, // размер шрифта (если null, то автоматически: portrait - 34px, landscape - 28px)
])

@php
    // Определяем размеры
    $defaultWidth = $size === 'portrait' ? 60 : 80;
    $defaultHeight = match ($size) {
        'portrait' => 80,
        'landscape-compact' => 30,
        default => 60,
    };
    $widthValue = $defaultWidth;
    $heightValue = $defaultHeight;

    if ($width !== null) {
        $unit = '';
        $rawWidth = $width;

        if (is_numeric($rawWidth)) {
            $widthValue = (float) $rawWidth;
        } elseif (is_string($rawWidth)) {
            $rawWidth = trim($rawWidth);
            if (preg_match('/^(\d+(?:\.\d+)?)([a-z%]*)$/i', $rawWidth, $matches)) {
                $widthValue = (float) $matches[1];
                $unit = $matches[2] ?? '';
            } else {
                $widthValue = $defaultWidth;
            }
        }

        $heightValue = $widthValue * ($defaultHeight / $defaultWidth);

        $width = $unit ? $widthValue . $unit : $widthValue;
        $height = $unit ? $heightValue . $unit : $heightValue;
    } else {
        $width = $defaultWidth;
        $height = $defaultHeight;
    }

    // Определяем viewBox на основе размера
    if ($size === 'portrait') {
        $viewBoxCoords = '0 0 190 270';
        $paperPath = 'M10 10 H140 L180 50 V240 H10 Z';
        $foldPoints = '140,10 140,50 180,50';
        $linePath = 'M140 12 V50 H180';
        $foreignObjectX = 20;
        $foreignObjectY = 60;
        $foreignObjectWidth = 140;
        $foreignObjectHeight = 140;
    } elseif ($size === 'landscape-compact') {
        $viewBoxCoords = '0 0 240 90';
        $paperPath = 'M2 2 H212 L238 28 V88 H2 Z';
        $foldPoints = '212,2 212,28 238,28';
        $linePath = 'M212 2 V28 H238';
        $foreignObjectX = 16;
        $foreignObjectY = 16;
        $foreignObjectWidth = 208;
        $foreignObjectHeight = 58;
    } else {
        $viewBoxCoords = '0 0 260 200';
        $paperPath = 'M10 10 H210 L250 50 V170 H10 Z';
        $foldPoints = '210,10 210,50 250,50';
        $linePath = 'M210 12 V50 H250';
        $foreignObjectX = 25;
        $foreignObjectY = 50;
        $foreignObjectWidth = 210;
        $foreignObjectHeight = 90;
    }

    // Определяем размер шрифта (адаптивный по умолчанию)
    if ($fontSize === null) {
        $fontSize = $size === 'portrait' ? '34px' : '28px';
    }

    // Определяем aria-label
    $ariaLabelValue = $ariaLabel ?? $text;

    // Определяем классы Bootstrap
    $buttonClass = 'paper-btn btn-' . $color . ' p-0 paper-' . $size;

    // Определяем атрибуты для кнопки/ссылки
    $tag = $href || $route ? 'a' : 'button';

    // Получаем существующий класс из атрибутов (если передан)
    $existingClass = '';
    if (is_object($attributes) && method_exists($attributes, 'get')) {
        $existingClass = $attributes->get('class', '');
    } elseif (is_array($attributes) && isset($attributes['class'])) {
        $existingClass = $attributes['class'];
    }

    // Объединяем классы
    $mergedClass = trim($buttonClass . ' ' . $existingClass);

    // Убеждаемся, что $attributes является объектом Attributes
    if (!is_object($attributes) || !method_exists($attributes, 'merge')) {
        $attributes = \Illuminate\View\ComponentAttributeBag::make($attributes ?? []);
    }

    $attributes = $attributes->merge([
        'class' => $mergedClass,
        'aria-label' => $ariaLabelValue,
    ]);

    if ($href) {
        $attributes = $attributes->merge(['href' => $href]);
    } elseif ($route) {
        $attributes = $attributes->merge(['href' => route($route)]);
    }

    if ($action) {
        $attributes = $attributes->merge(['onclick' => $action]);
    }

    // Если есть кастомные цвета, добавляем их в style
    $customStyle = '';
    if ($customColors && is_array($customColors)) {
        $styleParts = [];
        if (isset($customColors['fold'])) $styleParts[] = '--fold:' . $customColors['fold'];
        if (isset($customColors['stroke'])) $styleParts[] = '--stroke:' . $customColors['stroke'];
        if (isset($customColors['text'])) $styleParts[] = '--text:' . $customColors['text'];
        if (isset($customColors['paper'])) $styleParts[] = '--paper:' . $customColors['paper'];
        if (!empty($styleParts)) {
            $customStyle = ' style="' . implode('; ', $styleParts) . '"';
        }
    }
@endphp

<{{ $tag }} {{ $attributes }}>
<svg viewBox="{{ $viewBoxCoords }}" width="{{ $width }}" height="{{ $height }}"
     preserveAspectRatio="xMidYMid meet" xmlns="http://www.w3.org/2000/svg"{!! $customStyle !!}>
    <!-- лист -->
    <path class="paper" d="{{ $paperPath }}"/>
    <!-- уголок -->
    <polygon class="fold" points="{{ $foldPoints }}"/>
    <!-- линия сгиба -->
    <path class="line" d="{{ $linePath }}"/>
    <!-- текст с переносом -->
    <foreignObject x="{{ $foreignObjectX }}" y="{{ $foreignObjectY }}"
                   width="{{ $foreignObjectWidth }}" height="{{ $foreignObjectHeight }}">
        <div xmlns="http://www.w3.org/1999/xhtml"
             style="font: {{ $fontSize }} Arial, sans-serif;
                        text-align: center;
                        display: flex;
                        align-items: center;
                        justify-content: center;
                        height: 100%;
                        width: 100%;
                        word-wrap: break-word;
                        overflow-wrap: break-word;
                        word-break: break-word;
                        white-space: normal;
                        hyphens: auto;">
            {{ $text }}
        </div>
    </foreignObject>
</svg>
</{{ $tag }}>

