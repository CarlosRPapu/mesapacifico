<?php
namespace App\Http\Controllers\Restaurant;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\RestaurantTheme;
use App\Services\ImageService;
use App\Services\PaymentMethodsService;
use App\Services\WhatsAppNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
class SetupController extends Controller
{
    public function category(Request $request){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);
        $data=$request->validate(['name'=>['required','string','max:80']],[
            'name.required'=>'El nombre de la categoría es obligatorio. Escríbelo para continuar.',
            'name.max'=>'El nombre de la categoría es demasiado largo. Máximo 80 caracteres; acórtalo.',
        ],['name'=>'nombre de la categoría']);
        $r->categories()->create(['name'=>$data['name'],'sort_order'=>($r->categories()->max('sort_order')??0)+1]);
        return back()->with('ok','Categoría creada.');
    }
    public function table(Request $request){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);
        $data=$request->validate(['name'=>['required','string','max:80']],[
            'name.required'=>'El nombre de la mesa es obligatorio. Escríbelo para continuar.',
            'name.max'=>'El nombre de la mesa es demasiado largo. Máximo 80 caracteres; acórtalo.',
        ],['name'=>'nombre de la mesa']);
        $table=$r->tables()->create(['name'=>$data['name'],'code'=>Str::upper(Str::random(10))]);
        $r->business->smartLinks()->create(['restaurant_id'=>$r->id,'restaurant_table_id'=>$table->id,'type'=>'menu','code'=>Str::lower(Str::random(12))]);
        return back()->with('ok','Mesa creada con NFC/QR inteligente.');
    }
    public function profile(Request $request, ImageService $images){
        $business=$request->user()->business; $r=$business?->restaurant; abort_unless($r,404);
        $data=$request->validate([
            'name'=>['required','string','max:150'],'description'=>['nullable','string','max:1000'],'phone'=>['nullable','string','max:30'],'whatsapp'=>['nullable','string','max:30'],'address'=>['nullable','string','max:255'],'maps_url'=>['nullable','url'],'latitude'=>['nullable','numeric','between:-90,90'],'longitude'=>['nullable','numeric','between:-180,180'],'instagram'=>['nullable','string','max:120'],'status'=>['required','in:open,closed'],
            'logo'=>['nullable','file','max:15360','mimetypes:'.ImageService::ACCEPTED_MIMES], 'cover'=>['nullable','file','max:15360','mimetypes:'.ImageService::ACCEPTED_MIMES]
        ],[
            'name.required'=>'El nombre del negocio es obligatorio. Escríbelo para continuar.',
            'name.max'=>'El nombre del negocio es demasiado largo. Máximo 150 caracteres; acórtalo.',
            'description.max'=>'La descripción es demasiado larga. Máximo 1000 caracteres; acórtala.',
            'phone.max'=>'El teléfono es demasiado largo. Máximo 30 caracteres; acórtalo.',
            'whatsapp.max'=>'El WhatsApp es demasiado largo. Máximo 30 caracteres; acórtalo.',
            'address.max'=>'La dirección es demasiado larga. Máximo 255 caracteres; acórtala.',
            'maps_url.url'=>'El enlace de Google Maps no es una URL válida. Debe empezar con https://.',
            'latitude.numeric'=>'La latitud del restaurante debe ser un número. Escríbela con punto decimal (ej. 4.7110).',
            'latitude.between'=>'La latitud del restaurante debe estar entre -90 y 90. Corrige el valor.',
            'longitude.numeric'=>'La longitud del restaurante debe ser un número. Escríbela con punto decimal (ej. -74.0721).',
            'longitude.between'=>'La longitud del restaurante debe estar entre -180 y 180. Corrige el valor.',
            'instagram.max'=>'El Instagram es demasiado largo. Máximo 120 caracteres; acórtalo.',
            'status.required'=>'Debes indicar si el restaurante está abierto o cerrado. Elige una opción.',
            'status.in'=>'El estado seleccionado no es válido. Elige Abierto o Cerrado.',
            'logo.file'=>'El logo debe ser un archivo válido. Selecciona una imagen.',
            'logo.max'=>'El logo es demasiado grande. Usa una imagen de máximo 15 MB.',
            'logo.mimetypes'=>'El formato del logo no es compatible. Usa JPG, PNG, WEBP, GIF, AVIF, HEIC/HEIF, BMP o TIFF.',
            'cover.file'=>'La portada debe ser un archivo válido. Selecciona una imagen.',
            'cover.max'=>'La portada es demasiado grande. Usa una imagen de máximo 15 MB.',
            'cover.mimetypes'=>'El formato de la portada no es compatible. Usa JPG, PNG, WEBP, GIF, AVIF, HEIC/HEIF, BMP o TIFF.',
        ],[
            'name'=>'nombre del negocio','description'=>'descripción','phone'=>'teléfono','whatsapp'=>'WhatsApp','address'=>'dirección','maps_url'=>'enlace de Google Maps','latitude'=>'latitud del restaurante','longitude'=>'longitud del restaurante','instagram'=>'Instagram','status'=>'estado','logo'=>'logo','cover'=>'portada',
        ]);
        $business->update(['name'=>$data['name']]);
        if($request->hasFile('logo'))$business->update(['logo_path'=>$images->store($request->file('logo'),'businesses/'.$business->id)]);
        $rdata=collect($data)->only(['description','phone','whatsapp','address','maps_url','latitude','longitude','instagram','status'])->all();
        if($request->hasFile('cover'))$rdata['cover_path']=$images->store($request->file('cover'),'restaurants/'.$r->id);
        $r->update($rdata);
        return back()->with('ok','Información actualizada.');
    }
    public function appearance(Request $request){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);

        $data=$request->validate([
            'theme_palette'=>['required','string',Rule::in(RestaurantTheme::keys())],
        ],[
            'theme_palette.required'=>'Selecciona una paleta de color para tu menú.',
            'theme_palette.string'=>'La paleta seleccionada no es válida. Elige una de las opciones disponibles.',
            'theme_palette.in'=>'La paleta seleccionada no es válida. Elige una de las opciones disponibles.',
        ],[
            'theme_palette'=>'paleta de color',
        ]);

        $r->update(['theme_palette'=>$data['theme_palette']]);
        return back()->with('ok','Apariencia del menú actualizada.');
    }
    public function commandSettings(Request $request){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);

        $data=$request->validate([
            'order_flow_mode'=>['required','string',Rule::in(\App\Models\Restaurant::orderFlowModes())],
            'command_output_mode'=>['required','string',Rule::in(\App\Models\Restaurant::commandOutputModes())],
            'ticket_paper_width'=>['required','string',Rule::in(\App\Models\Restaurant::ticketPaperWidths())],
            'show_prices_on_ticket'=>['nullable','boolean'],
        ],[
            'order_flow_mode.required'=>'Elige cómo quieres gestionar las comandas de mesa.',
            'order_flow_mode.in'=>'El modo de comandas seleccionado no es válido.',
            'command_output_mode.required'=>'Elige cómo se entregarán las comandas.',
            'command_output_mode.in'=>'El modo de salida seleccionado no es válido.',
            'ticket_paper_width.required'=>'Elige el ancho de papel del ticket.',
            'ticket_paper_width.in'=>'El ancho de papel seleccionado no es válido.',
            'show_prices_on_ticket.boolean'=>'El valor de mostrar precios no es válido.',
        ],[
            'order_flow_mode'=>'modo de comandas',
            'command_output_mode'=>'modo de salida',
            'ticket_paper_width'=>'ancho de papel',
            'show_prices_on_ticket'=>'mostrar precios',
        ]);

        $r->update([
            'order_flow_mode'=>$data['order_flow_mode'],
            'command_output_mode'=>$data['command_output_mode'],
            'ticket_paper_width'=>$data['ticket_paper_width'],
            'show_prices_on_ticket'=>$request->boolean('show_prices_on_ticket'),
        ]);

        return back()->with('ok','Configuración de comandas actualizada.');
    }

    public function staff(Request $request){
        $business=$request->user()->business; abort_unless($business,404);
        $data=$request->validate(['name'=>['required','string','max:120'],'email'=>['required','email','unique:users,email'],'role'=>['required','in:cashier,waiter,kitchen,delivery'],'password'=>['required','string','min:8'],'pin'=>['required','digits:4']],[
            'name.required'=>'El nombre del usuario es obligatorio. Escríbelo para continuar.',
            'name.max'=>'El nombre del usuario es demasiado largo. Máximo 120 caracteres; acórtalo.',
            'email.required'=>'El correo del usuario es obligatorio. Escríbelo para continuar.',
            'email.email'=>'El correo no tiene un formato válido. Escribe algo como nombre@dominio.com.',
            'email.unique'=>'Ese correo ya está registrado. Usa uno distinto.',
            'role.required'=>'Debes elegir un rol. Selecciona una opción de la lista.',
            'role.in'=>'El rol seleccionado no es válido. Elige Cajero, Mesero, Cocina o Domiciliario.',
            'password.required'=>'La contraseña inicial es obligatoria. Defínela para continuar.',
            'password.min'=>'La contraseña debe tener al menos 8 caracteres. Añade caracteres hasta llegar a 8.',
            'pin.required'=>'El PIN es obligatorio. Escribe sus 4 dígitos para continuar.',
            'pin.digits'=>'El PIN debe ser exactamente 4 dígitos numéricos. Escribe solo números, 4 en total.',
        ],[
            'name'=>'nombre del usuario','email'=>'correo del usuario','role'=>'rol','password'=>'contraseña inicial','pin'=>'PIN',
        ]);

        $restaurant=$business->restaurant;

        if($restaurant && ! $restaurant->canAddUser()){
            $max=$restaurant->maxUsers();
            return back()->withErrors(['plan'=>'Tu plan permite hasta '.$max.' usuarios.']);
        }

        User::create(['business_id'=>$business->id,'name'=>$data['name'],'email'=>$data['email'],'role'=>$data['role'],'password'=>$data['password'],'pin_hash'=>Hash::make($data['pin']),'active'=>true]);
        return back()->with('ok','Usuario creado.');
    }
    public function staffUpdate(Request $request, User $user){
        $business=$request->user()->business; abort_unless($business,404);
        abort_unless((int)$user->business_id===(int)$business->id,404);
        abort_if($user->role===User::ROLE_OWNER,403,'No puedes editar la cuenta del propietario.');

        $data=$request->validate([
            'name'=>['required','string','max:120'],
            'email'=>['required','email',Rule::unique('users','email')->ignore($user->id)],
            'role'=>['required','in:cashier,waiter,kitchen,delivery'],
            'pin'=>['nullable','digits:4'],
            'password'=>['nullable','string','min:8'],
        ],[
            'name.required'=>'El nombre del usuario es obligatorio. Escríbelo para continuar.',
            'name.max'=>'El nombre del usuario es demasiado largo. Máximo 120 caracteres; acórtalo.',
            'email.required'=>'El correo del usuario es obligatorio. Escríbelo para continuar.',
            'email.email'=>'El correo no tiene un formato válido. Escribe algo como nombre@dominio.com.',
            'email.unique'=>'Ese correo ya está registrado en otra cuenta. Usa uno distinto.',
            'role.required'=>'Debes elegir un rol. Selecciona una opción de la lista.',
            'role.in'=>'El rol seleccionado no es válido. Elige Cajero, Mesero, Cocina o Domiciliario.',
            'pin.digits'=>'El PIN debe ser exactamente 4 dígitos numéricos. Escribe solo números, 4 en total.',
            'password.min'=>'La contraseña debe tener al menos 8 caracteres. Añade caracteres hasta llegar a 8.',
        ],[
            'name'=>'nombre del usuario','email'=>'correo del usuario','role'=>'rol','pin'=>'PIN','password'=>'nueva contraseña',
        ]);

        $user->update([
            'name'=>$data['name'],
            'email'=>$data['email'],
            'role'=>$data['role'],
        ]);

        if(isset($data['pin']) && $data['pin']!==null && $data['pin']!==''){
            $user->update(['pin_hash'=>Hash::make($data['pin'])]);
        }

        if(isset($data['password']) && $data['password']!==null && $data['password']!==''){
            $user->update(['password'=>$data['password']]);
        }

        return back()->with('ok','Usuario actualizado.');
    }
    public function staffDestroy(Request $request, User $user){
        $business=$request->user()->business; abort_unless($business,404);
        abort_unless((int)$user->business_id===(int)$business->id,404);
        abort_if($user->role===User::ROLE_OWNER,403,'No puedes eliminar la cuenta del propietario.');

        $request->validate(['confirm'=>['required','in:ELIMINAR']], [
            'confirm.required'=>'Escribe ELIMINAR para confirmar la eliminación.',
            'confirm.in'=>'La confirmación es incorrecta. Escribe ELIMINAR.',
        ], ['confirm'=>'confirmación']);

        $user->delete();

        return back()->with('ok','Usuario eliminado.');
    }
    public function paymentMethods(Request $request, PaymentMethodsService $payments){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);

        $request->validate([
            'payment_methods'=>['required','array','min:1'],
            'payment_methods.*'=>['string','in:'.implode(',',$payments->keys())],
            'payment_details'=>['nullable','array'],
            'payment_details.*.titular'=>['nullable','string','max:120'],
            'payment_details.*.entidad'=>['nullable','string','max:120'],
            'payment_details.*.llave'=>['nullable','string','max:80'],
            'payment_details.*.numero'=>['nullable','string','max:80'],
            'payment_details.*.instruccion'=>['nullable','string','max:300'],
            'payment_proof_required'=>['nullable'],
        ],[
            'payment_methods.required'=>'Activa al menos un medio de pago para que tus clientes puedan pagar.',
            'payment_methods.array'=>'La selección de medios de pago no es válida. Vuelve a intentarlo.',
            'payment_methods.min'=>'Activa al menos un medio de pago para que tus clientes puedan pagar.',
            'payment_methods.*.in'=>'Uno de los medios de pago no es válido. Vuelve a seleccionar de la lista.',
            'payment_details.*.titular.max'=>'El titular es demasiado largo. Máximo 120 caracteres; acórtalo.',
            'payment_details.*.entidad.max'=>'La entidad o billetera es demasiado larga. Máximo 120 caracteres; acórtala.',
            'payment_details.*.llave.max'=>'La llave o alias es demasiado largo. Máximo 80 caracteres; acórtalo.',
            'payment_details.*.numero.max'=>'El número o cuenta es demasiado largo. Máximo 80 caracteres; acórtalo.',
            'payment_details.*.instruccion.max'=>'La instrucción es demasiado larga. Máximo 300 caracteres; acórtala.',
        ],[
            'payment_methods'=>'medios de pago',
            'payment_details'=>'detalles de los medios de pago',
        ]);

        $payments->persist($r,[
            'payment_methods'=>$request->input('payment_methods',[]),
            'payment_details'=>$request->input('payment_details',[]),
            'payment_proof_required'=>$request->boolean('payment_proof_required'),
        ]);

        return back()->with('ok','Medios de pago actualizados.');
    }
    public function ordersPause(Request $request)
    {
        $r=$request->user()->business?->restaurant; abort_unless($r,404);

        $data=$request->validate([
            'paused'=>['required','boolean'],
            'reason'=>['nullable','string','max:120'],
        ],[
            'paused.required'=>'No se indicó si los pedidos deben pausarse o reanudarse.',
            'paused.boolean'=>'El estado de pausa no es válido. Vuelve a intentarlo.',
            'reason.max'=>'El motivo de la pausa es demasiado largo. Máximo 120 caracteres; acórtalo.',
        ],[
            'paused'=>'estado de pausa',
            'reason'=>'motivo de la pausa',
        ]);

        $config=is_array($r->whatsapp_config)?$r->whatsapp_config:[];

        if((bool)$data['paused']){
            $config['orders_paused']=true;
            $config['orders_paused_at']=now()->toIso8601String();

            $reason=trim((string)($data['reason']??''));

            if($reason!==''){
                $config['orders_pause_reason']=Str::limit($reason,120,'');
            }else{
                unset($config['orders_pause_reason']);
            }
        }else{
            $config['orders_paused']=false;
            unset($config['orders_pause_reason'],$config['orders_paused_at']);
        }

        // El ajuste manual se respeta hasta el próximo cambio de horario;
        // luego el horario vuelve a tomar el control automáticamente.
        $manualUntil=$r->nextOrderScheduleTransition();

        if($manualUntil!==null){
            $config['orders_manual_until']=$manualUntil->toIso8601String();
        }else{
            unset($config['orders_manual_until']);
        }

        // Pausa unificada: el interruptor general también pausa los domicilios
        // para que web, panel y bot compartan el mismo estado.
        $r->update([
            'whatsapp_config'=>$config,
            'delivery_paused'=>(bool)$data['paused'],
        ]);

        return back()->with('ok', (bool)$data['paused'] ? 'Pedidos y domicilios pausados.' : 'Pedidos y domicilios reanudados.');
    }

    public function schedule(Request $request)
    {
        $r=$request->user()->business?->restaurant; abort_unless($r,404);

        $data=$request->validate([
            'opening_hours'=>['required','array'],
            'opening_hours.*.enabled'=>['nullable','boolean'],
            'opening_hours.*.open'=>['nullable','date_format:H:i'],
            'opening_hours.*.close'=>['nullable','date_format:H:i'],
        ],[
            'opening_hours.required'=>'El horario no es válido. Vuelve a intentarlo.',
            'opening_hours.array'=>'El horario no es válido. Vuelve a intentarlo.',
            'opening_hours.*.enabled.boolean'=>'El estado de un día no es válido.',
            'opening_hours.*.open.date_format'=>'La hora de apertura no es válida. Usa el formato HH:MM.',
            'opening_hours.*.close.date_format'=>'La hora de cierre no es válida. Usa el formato HH:MM.',
        ],[
            'opening_hours'=>'horario',
            'opening_hours.*.enabled'=>'estado del día',
            'opening_hours.*.open'=>'hora de apertura',
            'opening_hours.*.close'=>'hora de cierre',
        ]);

        $config=is_array($r->whatsapp_config)?$r->whatsapp_config:[];
        $hours=[];

        foreach(range(1,7) as $iso){
            $entry=$data['opening_hours'][$iso] ?? $data['opening_hours'][(string)$iso] ?? [];
            $entry=is_array($entry)?$entry:[];

            $enabled=(bool)($entry['enabled']??false);
            $open=trim((string)($entry['open']??''));
            $close=trim((string)($entry['close']??''));

            if($enabled && $open!=='' && $close===''){
                throw ValidationException::withMessages([
                    'opening_hours.'.$iso.'.close'=>'Indica la hora de cierre de este día (formato HH:MM).',
                ]);
            }

            if($enabled && $close!=='' && $open===''){
                throw ValidationException::withMessages([
                    'opening_hours.'.$iso.'.open'=>'Indica la hora de apertura de este día (formato HH:MM).',
                ]);
            }

            $hours[$iso]=[
                'enabled'=>$enabled,
                'open'=>$open!==''?$open:null,
                'close'=>$close!==''?$close:null,
            ];
        }

        $config['opening_hours']=$hours;
        $r->update(['whatsapp_config'=>$config]);

        return back()->with('ok','Horario de apertura actualizado.');
    }

    public function whatsapp(Request $request){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);
        $data=$request->validate([
            'whatsapp_provider'=>['required','in:evolution,cloud_api,wa_me'],
            'base_url'=>['nullable','url','max:255'],
            'instance'=>['nullable','string','max:120'],
            'api_key'=>['nullable','string','max:1000'],
            'payment_alias'=>['nullable','string','max:120'],
            'payment_cbu'=>['nullable','string','max:40'],
            'account_holder'=>['nullable','string','max:120'],
            'bank_name'=>['nullable','string','max:120'],
            'cash_start_time'=>['nullable','date_format:H:i'],
            'cash_end_time'=>['nullable','date_format:H:i'],
            'timezone'=>['nullable','timezone'],
        ],[
            'whatsapp_provider.required'=>'Debes elegir un proveedor de WhatsApp. Selecciona una opción de la lista.',
            'whatsapp_provider.in'=>'El proveedor seleccionado no es válido. Elige Evolution API, Cloud API o wa.me.',
            'base_url.url'=>'La URL base no es válida. Debe empezar con https:// (ej. https://evolution.midominio.com).',
            'base_url.max'=>'La URL base es demasiado larga. Máximo 255 caracteres; acórtala.',
            'instance.max'=>'La instancia es demasiado larga. Máximo 120 caracteres; acórtala.',
            'api_key.max'=>'La API key es demasiado larga. Máximo 1000 caracteres; acórtala.',
            'payment_alias.max'=>'El alias de pago es demasiado largo. Máximo 120 caracteres; acórtalo.',
            'payment_cbu.max'=>'El CBU/CVU es demasiado largo. Máximo 40 caracteres; acórtalo.',
            'account_holder.max'=>'El titular de la cuenta es demasiado largo. Máximo 120 caracteres; acórtalo.',
            'bank_name.max'=>'El banco es demasiado largo. Máximo 120 caracteres; acórtalo.',
            'cash_start_time.date_format'=>'La hora de inicio de efectivo no es válida. Usa el formato HH:MM.',
            'cash_end_time.date_format'=>'La hora de fin de efectivo no es válida. Usa el formato HH:MM.',
            'timezone.timezone'=>'La zona horaria no es válida. Usa un identificador como America/Bogota.',
        ],[
            'whatsapp_provider'=>'proveedor de WhatsApp','base_url'=>'URL base','instance'=>'instancia','api_key'=>'API key','payment_alias'=>'alias de pago','payment_cbu'=>'CBU/CVU','account_holder'=>'titular de la cuenta','bank_name'=>'banco','cash_start_time'=>'hora de inicio de efectivo','cash_end_time'=>'hora de fin de efectivo','timezone'=>'zona horaria',
        ]);

        if ($data['whatsapp_provider'] === 'evolution' && ! $r->whatsappBotEnabled()) {
            return back()->withErrors(['whatsapp_provider' => 'Tu plan actual no incluye el bot de WhatsApp con IA (Evolution API). Elige wa.me o actualiza tu plan.']);
        }

        $config=is_array($r->whatsapp_config)?$r->whatsapp_config:[];

        foreach(['base_url','instance','payment_alias','payment_cbu','account_holder','bank_name','cash_start_time','cash_end_time','timezone'] as $key){
            $value=trim((string)($data[$key]??''));

            if($value===''){
                unset($config[$key]);
            }else{
                $config[$key]=$value;
            }
        }

        $apiKey=trim((string)($data['api_key']??''));

        if($apiKey!==''){
            $config['api_key']=Crypt::encryptString($apiKey);
        }

        $r->update(['whatsapp_provider'=>$data['whatsapp_provider'],'whatsapp_config'=>$config]);

        return back()->with('ok','Configuración de WhatsApp actualizada.');
    }
    public function whatsappTest(Request $request, WhatsAppNotificationService $whatsapp){
        $r=$request->user()->business?->restaurant; abort_unless($r,404);
        $data=$request->validate(['to'=>['nullable','string','max:40']],[
            'to.max'=>'El número de WhatsApp es demasiado largo. Máximo 40 caracteres; acórtalo.',
        ],['to'=>'número de WhatsApp']);
        $to=trim((string)($data['to']??'')) ?: trim((string)($r->whatsapp ?: $r->phone));

        if($to===''){
            return back()->withErrors(['to'=>'Ingresa un número de WhatsApp para la prueba.']);
        }

        $message='Prueba de conexión de '.($r->business?->name ?? 'tu restaurante').'. Si recibes este mensaje, las notificaciones automáticas están funcionando.';
        $result=$whatsapp->send($r,$to,$message,['event'=>'connection_test','restaurant_id'=>$r->id]);

        if(($result['success']??false)===true){
            if(($result['requires_manual_action']??false)===true){
                return back()->withErrors(['to'=>'Ese proveedor requiere abrir un enlace manual. Configura Evolution API para el envío automático.']);
            }

            return back()->with('ok','Mensaje de prueba enviado con '.($result['driver']??'whatsapp').'.');
        }

        return back()->withErrors(['to'=>'No se pudo enviar: '.($result['error']??'error desconocido')]);
    }
}
