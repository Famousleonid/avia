<table style="border-collapse: collapse; width: 100%;" cellpadding="6">
    <tbody>
    @foreach($rows as [$label, $value])
        <tr>
            <th scope="row" align="left" style="border-bottom: 1px solid #ddd;">{!! $label !!}</th>
            <td style="border-bottom: 1px solid #ddd;">{!! $value !!}</td>
        </tr>
    @endforeach
    </tbody>
</table>
