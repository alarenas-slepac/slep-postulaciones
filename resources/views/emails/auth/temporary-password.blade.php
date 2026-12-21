@extends('emails.layouts.institutional')

@section('title', 'Cambia tu contraseña del SGA')
@section('preheader', 'Usa la clave temporal y el enlace de este correo para definir tu nueva contraseña.')

@section('content')
    <p>Un administrador del SGA solicitó restablecer la contraseña de tu cuenta.</p>
    <p>Tu clave temporal es <strong><code style="font-size:18px;word-break:break-all">{{ $temporary }}</code></strong></p>
    <p>Abre el enlace, escribe la clave temporal y confirma tu nueva contraseña. La clave temporal solo sirve para este cambio.</p>
    <p><a href="{{ $changeUrl }}" style="display:inline-block;padding:12px 20px;background:#0b5ed7;border-radius:10px;color:#fff;font-weight:bold;text-decoration:none">Cambiar contraseña</a></p>
    <p>El enlace es de un solo uso y vence el {{ $expires }} (hora de Chile continental). Si recibes varios avisos, usa el más reciente.</p>
    <p>Si el botón no funciona, copia y pega este enlace en tu navegador.</p>
    <p style="word-break:break-all">{{ $changeUrl }}</p>
    <p>No compartas este mensaje. Si no solicitaste el cambio, comunícate con el administrador del SGA.</p>
@endsection
