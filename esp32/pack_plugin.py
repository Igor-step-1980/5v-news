import sys,os,subprocess,json,re,base64,hashlib
from nacl.secret import SecretBox
src,out=sys.argv[1],sys.argv[2]; note=sys.argv[3] if len(sys.argv)>3 else ''
v=re.search(r"'ESP32C_VERSION', '([\d.]+)'",open(src+'/esp32-cloud.php').read())[1]
for d,_,fs in os.walk(src):
    for x in fs:
        if x.endswith('.php') and '--skip-lint' not in sys.argv: subprocess.check_call(['php','-l',d+'/'+x],stdout=subprocess.DEVNULL)
key=base64.b64decode(re.search(r"return '([^']+)'",open(src+'/inc/update-key.php').read())[1])
z='/tmp/p_%s.zip'%v
if os.path.exists(z): os.remove(z)
subprocess.check_call(['zip','-qr',z,os.path.basename(src)],cwd=os.path.dirname(src))
os.makedirs(out,exist_ok=True)
for f in os.listdir(out):
    if f.endswith('.enc'): os.remove(out+'/'+f)
fn='esp32-cloud-%s.enc'%v; open(out+'/'+fn,'wb').write(SecretBox(key).encrypt(open(z,'rb').read()))
json.dump(dict(version=v,file=fn,notes=note),open(out+'/version.json','w'),ensure_ascii=False,indent=1); print(v,os.path.getsize(out+'/'+fn))
