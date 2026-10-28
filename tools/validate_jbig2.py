#!/usr/bin/env python3
"""Compare PHP JBIG2 bytes with independently maintained libjbig2dec (test only)."""
import argparse,ctypes as c,hashlib,json,pathlib,subprocess
ROOT=pathlib.Path(__file__).resolve().parents[1]
class Image(c.Structure):
    _fields_=[('width',c.c_uint32),('height',c.c_uint32),('stride',c.c_uint32),('data',c.POINTER(c.c_uint8)),('refcount',c.c_int)]
CB=c.CFUNCTYPE(None,c.c_void_p,c.c_char_p,c.c_int,c.c_uint32)
class Oracle:
    def __init__(self,library):
        self.lib=c.CDLL(library);lib=self.lib
        lib.jbig2_ctx_new_imp.argtypes=[c.c_void_p,c.c_int,c.c_void_p,CB,c.c_void_p,c.c_int,c.c_int];lib.jbig2_ctx_new_imp.restype=c.c_void_p
        lib.jbig2_data_in.argtypes=[c.c_void_p,c.c_char_p,c.c_size_t];lib.jbig2_data_in.restype=c.c_int
        lib.jbig2_page_out.argtypes=[c.c_void_p];lib.jbig2_page_out.restype=c.POINTER(Image)
        lib.jbig2_release_page.argtypes=[c.c_void_p,c.POINTER(Image)];lib.jbig2_ctx_free.argtypes=[c.c_void_p]
        lib.jbig2_make_global_ctx.argtypes=[c.c_void_p];lib.jbig2_make_global_ctx.restype=c.c_void_p
        lib.jbig2_global_ctx_free.argtypes=[c.c_void_p]
        self.version=20
    def decode(self,data,globals=None):
        errors=[]
        @CB
        def callback(_,message,severity,segment):
            if severity>=2:errors.append({'severity':severity,'segment':segment,'message':message.decode()})
        lib=self.lib;global_ctx=None;global_decoder=None
        if globals:
            global_decoder=lib.jbig2_ctx_new_imp(None,1,None,callback,None,0,self.version)
            if not global_decoder:raise RuntimeError('libjbig2dec 0.20 ABI required')
            if lib.jbig2_data_in(global_decoder,globals,len(globals))<0:raise RuntimeError(errors)
            global_ctx=lib.jbig2_make_global_ctx(global_decoder)
        ctx=lib.jbig2_ctx_new_imp(None,1,global_ctx,callback,None,0,self.version)
        if not ctx:raise RuntimeError('libjbig2dec 0.20 ABI required')
        pages=[]
        try:
            rc=lib.jbig2_data_in(ctx,data,len(data))
            while image:=lib.jbig2_page_out(ctx):
                a=image.contents;raw=bytearray(b^255 for b in c.string_at(a.data,a.stride*a.height))
                if a.width%8:
                    for y in range(a.height):raw[(y+1)*a.stride-1]&=(255<<(8-a.width%8))&255
                pages.append({'width':a.width,'height':a.height,'samplesSha256':hashlib.sha256(raw).hexdigest(),'samples':raw.hex()});lib.jbig2_release_page(ctx,image)
            return {'returnCode':rc,'pages':pages,'diagnostics':errors}
        finally:
            lib.jbig2_ctx_free(ctx)
            if global_ctx:lib.jbig2_global_ctx_free(global_ctx)
            elif global_decoder:lib.jbig2_ctx_free(global_decoder)

class PopplerOracle:
    def __init__(self, executable, directory):
        self.executable=executable;self.directory=directory;directory.mkdir(parents=True,exist_ok=True)
    def embedded(self,data):
        # End-page/file control segments are standalone transport, not pixel data.
        # Remove only those when embedding the same encoded regions into a PDF image.
        output=[];offset=0
        while offset<len(data):
            start=offset;number=int.from_bytes(data[offset:offset+4],'big');flags=data[offset+4];count=data[offset+5]>>5;offset+=6
            if count==7:
                count=int.from_bytes(data[offset-1:offset+3],'big')&0x1fffffff;offset+=3+(count+8)//8
            offset+=count*(1 if number<=256 else 2 if number<=65536 else 4)+(4 if flags&64 else 1)
            length=int.from_bytes(data[offset:offset+4],'big');offset+=4+length
            if flags&63 not in [49,51]:output.append(data[start:offset])
        return b''.join(output)
    def decode(self,case,data,globals=None):
        from pypdf import PdfWriter
        from pypdf.generic import DictionaryObject,NameObject,NumberObject,DecodedStreamObject,EncodedStreamObject
        from PIL import Image as PillowImage
        writer=PdfWriter();w,h=case['width'],case['height'];page=writer.add_blank_page(w,h)
        image=EncodedStreamObject();image._data=self.embedded(data)
        image.update({NameObject('/Type'):NameObject('/XObject'),NameObject('/Subtype'):NameObject('/Image'),NameObject('/Width'):NumberObject(w),NameObject('/Height'):NumberObject(h),NameObject('/BitsPerComponent'):NumberObject(1),NameObject('/ColorSpace'):NameObject('/DeviceGray'),NameObject('/Filter'):NameObject('/JBIG2Decode')})
        if globals:
            stream=DecodedStreamObject();stream.set_data(self.embedded(globals));image[NameObject('/DecodeParms')]=DictionaryObject({NameObject('/JBIG2Globals'):writer._add_object(stream)})
        page[NameObject('/Resources')]=DictionaryObject({NameObject('/XObject'):DictionaryObject({NameObject('/Im'):writer._add_object(image)})})
        stream=DecodedStreamObject();stream.set_data(f'q {w} 0 0 {h} 0 0 cm /Im Do Q'.encode());page[NameObject('/Contents')]=writer._add_object(stream)
        path=self.directory/case['name'];writer.write(str(path)+'.pdf')
        result=subprocess.run([self.executable,'-png',str(path)+'.pdf',str(path)],capture_output=True,timeout=20)
        output={'returnCode':result.returncode,'diagnostics':result.stderr.decode(errors='replace')}
        try:
            with PillowImage.open(str(path)+'-000.png') as decoded:
                samples=decoded.convert('1').tobytes();output.update(width=decoded.width,height=decoded.height,samplesSha256=hashlib.sha256(samples).hexdigest())
        except (OSError,ValueError) as error:output['error']=str(error)
        return output

def main():
    ap=argparse.ArgumentParser();ap.add_argument('--php',default='php');ap.add_argument('--library',default='libjbig2dec.so.0');ap.add_argument('--pdfimages',default='pdfimages');ap.add_argument('--report',type=pathlib.Path,required=True);args=ap.parse_args()
    fixture_dir=ROOT/'tests/Jbig2/Fixtures';manifest=json.loads((fixture_dir/'manifest.json').read_text());php=json.loads(subprocess.run([args.php,str(ROOT/'tools/jbig2_export.php')],capture_output=True,text=True,check=True).stdout);oracle=Oracle(args.library);poppler=PopplerOracle(args.pdfimages,args.report.resolve().with_suffix(''));checks=[]
    for case in manifest['cases']:
        data=(fixture_dir/case['file']).read_bytes();global_data=(fixture_dir/case['globals']).read_bytes() if 'globals' in case else None
        native=oracle.decode(data,global_data);actual=php[case['name']];pdf=poppler.decode(case,data,global_data)
        expected={k:case[k] for k in ['width','height','samplesSha256']};php_ok=all(actual.get(k)==v for k,v in expected.items())
        native_ok=native['returnCode']==0 and len(native['pages'])==1 and all(native['pages'][0].get(k)==v for k,v in expected.items())
        poppler_ok=pdf['returnCode']==0 and all(pdf.get(k)==v for k,v in expected.items())
        proof=case['requiredProof'];proof_ok=native_ok if proof=='libjbig2dec' else poppler_ok if proof=='poppler' else True
        # A normative vector is explicitly NOT counted as independent-decoder validation.
        checks.append({'name':case['name'],'features':case['features'],'fixtureSha256':hashlib.sha256(data).hexdigest(),'fixtureHashVerified':hashlib.sha256(data).hexdigest()==case['sha256'],'requiredProof':proof,'oracleLimitation':case.get('oracleLimitation'),'php':actual,'libjbig2dec':native,'poppler':pdf,'phpPassed':php_ok,'libjbig2decPassed':native_ok,'popplerPassed':poppler_ok,'passed':php_ok and proof_ok and hashlib.sha256(data).hexdigest()==case['sha256']})
    counts={key:sum(c['requiredProof']==key for c in checks) for key in ['libjbig2dec','poppler','normative-vector']}
    report={'schema':2,'oracles':['libjbig2dec 0.20 (independent test-only shared library)',subprocess.run([args.pdfimages,'-v'],capture_output=True,text=True).stderr.strip()],'php':args.php,'passed':all(v['passed'] for v in checks),'independentCoverageComplete':counts['normative-vector']==0,'proofCounts':counts,'checks':checks};args.report.parent.mkdir(parents=True,exist_ok=True);args.report.write_text(json.dumps(report,indent=2)+'\n')
    print(json.dumps({'passed':report['passed'],'checks':len(checks),'proofCounts':counts,'failures':[v['name'] for v in checks if not v['passed']]}));return 0 if report['passed'] else 1
if __name__=='__main__':raise SystemExit(main())
