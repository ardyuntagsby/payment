import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:http/http.dart' as http;
import 'package:url_launcher/url_launcher.dart';
void main() => runApp(const MaterialApp(debugShowCheckedModeBanner: false, home: Checkout()));
class Checkout extends StatefulWidget {
  const Checkout({super.key});
  @override State<Checkout> createState() => _CheckoutState();
}
class _CheckoutState extends State<Checkout> {
  final name = TextEditingController();
  final email = TextEditingController();
  final amount = TextEditingController(text:'10000');
  final form = GlobalKey<FormState>();
  static const api = String.fromEnvironment('API_URL', defaultValue:'http://payment.test/index.php');
  String? order, token, paymentUrl;
  String status = 'Belum ada transaksi', error = '';
  bool busy = false;
  Future<Map<String,dynamic>> request(String action, Map<String,dynamic> body) async {
    final r = await http.post(Uri.parse('$api?action=$action'), headers:{'Content-Type':'application/json'},body:jsonEncode(body)).timeout(const Duration(seconds:35));
    final data = jsonDecode(r.body) as Map<String,dynamic>;
    if(r.statusCode>=400) throw Exception(data['error']??'HTTP ${r.statusCode}');
    return data;
  }
  Future<void> create() async {
    if(!form.currentState!.validate()) return;
    setState(() {busy=true; error='';});
    try {
      final d=await request('create',{'name':name.text.trim(),'email':email.text.trim(),'amount':int.parse(amount.text)});
      if(!mounted)return;
      setState(() {order=d['order_id']; token=d['access_token']; paymentUrl=d['redirect_url']; status=d['status'];});
    } catch(e){if(mounted)setState(()=>error='$e');} finally {if(mounted)setState(()=>busy=false);}
  }
  Future<void> pay() async {
    try {
      if(!await launchUrl(Uri.parse(paymentUrl!),webOnlyWindowName:'_blank')) throw Exception('Tidak dapat membuka halaman pembayaran');
    } catch(e){if(mounted)setState(()=>error='$e');}
  }
  Future<void> check() async {
    setState((){busy=true;error='';});
    try {final d=await request('status',{'order_id':order,'access_token':token}); if(mounted)setState(()=>status=d['status']);}
    catch(e){if(mounted)setState(()=>error='$e');} finally {if(mounted)setState(()=>busy=false);}
  }
  @override void dispose(){name.dispose();email.dispose();amount.dispose();super.dispose();}
  @override Widget build(BuildContext context) => Scaffold(
    backgroundColor:const Color(0xfff2f5fa), appBar:AppBar(title:const Text('Payment Gateway • Sandbox')),
    body:Center(child:SingleChildScrollView(padding:const EdgeInsets.all(24),child:ConstrainedBox(constraints:const BoxConstraints(maxWidth:540),child:Card(child:Padding(padding:const EdgeInsets.all(28),child:Form(key:form,child:Column(crossAxisAlignment:CrossAxisAlignment.stretch,children:[
      Text('Checkout pembayaran',style:Theme.of(context).textTheme.headlineSmall),const SizedBox(height:8),const Text('Midtrans Snap · Mode pengujian'),const SizedBox(height:24),
      TextFormField(controller:name,decoration:const InputDecoration(labelText:'Nama pelanggan',border:OutlineInputBorder()),validator:(v)=>v==null||v.trim().isEmpty?'Masukkan nama':null),const SizedBox(height:16),
      TextFormField(controller:email,decoration:const InputDecoration(labelText:'Email',border:OutlineInputBorder()),validator:(v)=>v==null||!v.contains('@')?'Masukkan email valid':null),const SizedBox(height:16),
      TextFormField(controller:amount,keyboardType:TextInputType.number,decoration:const InputDecoration(labelText:'Nominal (Rp)',border:OutlineInputBorder()),validator:(v){final n=int.tryParse(v??'');return n==null||n<1000||n>10000000?'Nominal Rp1.000–10.000.000':null;}),const SizedBox(height:20),
      FilledButton(onPressed:busy?null:create,child:const Text('Buat transaksi')),
      if(busy) const LinearProgressIndicator(),
      if(order!=null)...[const Divider(height:32),SelectableText('Order ID: $order'),const SizedBox(height:8),Text('Status: $status',style:TextStyle(fontWeight:FontWeight.bold,color:status=='paid'?Colors.green:null)),const SizedBox(height:12),FilledButton.tonal(onPressed:busy?null:pay,child:const Text('Buka halaman pembayaran')),OutlinedButton(onPressed:busy?null:check,child:const Text('Cek status pembayaran')),const Text('Setelah membayar di tab baru, kembali ke tab ini dan cek status.')],
      if(error.isNotEmpty) Text(error,style:const TextStyle(color:Colors.red)),
    ]))))))));
}
