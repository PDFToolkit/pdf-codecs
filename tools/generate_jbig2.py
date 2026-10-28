#!/usr/bin/env python3
"""Build factual T.88 Annex H and independently MQ-encoded synthetic fixtures.

Only test tooling invokes the Apache-2.0 Google jbig2enc encoder; PHP is not used
for generation. jbig2enc revision 4553595aa094cad7d55c4efc9657ea31db23c742.
Run with --encoder <binary compiled from tools/jbig2_encoder.cpp>.
"""
import argparse, hashlib, json, pathlib, struct, subprocess

ROOT = pathlib.Path(__file__).resolve().parents[1]
U32 = lambda n: struct.pack('>I', n)
U16 = lambda n: struct.pack('>H', n)
I32 = lambda n: struct.pack('>i', n)
BITS = lambda n, width: format(n, f'0{width}b')
PACK = lambda bits: bytes(int((bits+'0'*7)[i:i+8], 2) for i in range(0, len(bits), 8))


def segment(number, kind, data=b'', page=1, refs=(), retain=True, deferred=False):
    flags = kind | (128 if deferred else 0) | (64 if page>255 else 0)
    if len(refs) <= 4:
        retention=bytes([(len(refs)<<5) | ((1<<(len(refs)+1))-1 if retain else ((1<<(len(refs)+1))-2))])
    else:
        retention=U32(0xe0000000|len(refs))+bytes([255])*((len(refs)+8)//8)
        retention=retention[:-1]+bytes([(1<<((len(refs)+1)%8))-1]) if (len(refs)+1)%8 else retention
    size=1 if number<=256 else 2 if number<=65536 else 4
    return U32(number)+bytes([flags])+retention+b''.join(r.to_bytes(size,'big') for r in refs)+page.to_bytes(4 if page>255 else 1,'big')+U32(len(data))+data


def page(width, height, flags=64, striped=0):
    return U32(width)+U32(height)+bytes(8)+bytes([flags])+U16(striped)


def info(width, height, x=0, y=0, operator=0):
    return U32(width)+U32(height)+U32(x)+U32(y)+bytes([operator])


def get(image,x,y):
    return image[y][x] if 0<=y<len(image) and 0<=x<len(image[0]) else 0


def samples(image):
    return b''.join(PACK(''.join(str(1-value) for value in row)) for row in image)


class Generator:
    def __init__(self, encoder, output):
        self.encoder=encoder;self.output=output;self.manifest=[]
    def mq(self, commands):
        result=subprocess.run([str(self.encoder)],input='\n'.join(commands+['finish'])+'\n',text=True,capture_output=True,check=True)
        return [bytes.fromhex(line) for line in result.stdout.splitlines()]
    def add(self,name,data,image=None,features=(),globals=None,expected=None):
        path=self.output/(name+'.jb2');path.write_bytes(data)
        entry={'name':name,'file':path.name,'sha256':hashlib.sha256(data).hexdigest(),'features':list(features)}
        proof='libjbig2dec'
        reason=None
        if name.startswith('huffman-') or name.startswith('refinement-t') and name.endswith('tp0'):
            proof='poppler'
        if name=='generic-extended' or name.startswith('retained-') or name.startswith('refinement-t') and name.endswith('tp1') or name.startswith('halftone-') and name.endswith('default1'):
            proof='normative-vector'
            reason=('T.88 2018 7.4.6.2-3 and Figure3b; libjbig2dec/Poppler do not implement 12 AT' if name=='generic-extended' else
                    'T.88 7.4.2.2/E.3.7-8 context copies; libjbig2dec NYI and Poppler resets retained states' if name.startswith('retained-') else
                    'Intermediate-region transport plus 6.3.5.6 prediction; equivalent page-buffer variants compare with libjbig2dec' if name.startswith('refinement-') else
                    'T.88 6.6.5/7.4.5.1 HDEFPIXEL=1; libjbig2dec memset1 bug, all corresponding default0 cases compare independently')
        entry['requiredProof']=proof
        if reason:entry['oracleLimitation']=reason

        if globals is not None:
            path=self.output/(name+'.globals');path.write_bytes(globals);entry['globals']=path.name;entry['globalsSha256']=hashlib.sha256(globals).hexdigest()
        if image is not None:
            raw=samples(image);entry.update(width=len(image[0]),height=len(image),samples=raw.hex(),samplesSha256=hashlib.sha256(raw).hexdigest())
        if expected:entry.update(expected)
        self.manifest.append(entry)
    def generic(self,image,template=0,prediction=False,adaptive=None,extended=False,group='GB',skip=None):
        fixed=[[-1,-2],[0,-2],[1,-2],[-2,-1],[-1,-1],[0,-1],[1,-1],[2,-1],[-4,0],[-3,0],[-2,0],[-1,0]]
        nominal=[[3,-1],[-3,-1],[2,-2],[-2,-2]]
        if template==1:
            fixed=[[-1,-2],[0,-2],[1,-2],[2,-2],[-2,-1],[-1,-1],[0,-1],[1,-1],[2,-1],[-3,0],[-2,0],[-1,0]];nominal=[[3,-1]]
        elif template==2:
            fixed=[[-1,-2],[0,-2],[1,-2],[-2,-1],[-1,-1],[0,-1],[1,-1],[-2,0],[-1,0]];nominal=[[2,-1]]
        elif template==3:
            fixed=[[-3,-1],[-2,-1],[-1,-1],[0,-1],[1,-1],[-4,0],[-3,0],[-2,0],[-1,0]];nominal=[[2,-1]]
        if extended:
            fixed=[[-1,-1],[0,-1],[1,-1],[-1,0]];nominal=[[-2,0],[0,-2],[-2,-1],[-1,-2],[1,-2],[2,-1],[-3,0],[-4,0],[2,-2],[3,-1],[-2,-2],[-3,-1]]
        adaptive=adaptive or nominal
        locations=[(p,p) for p in fixed]+list(zip(nominal,adaptive));locations.sort(key=lambda pair:(pair[0][1],pair[0][0]))
        points=[actual for nominal,actual in locations];commands=[];typical=0
        for y,row in enumerate(image):
            desired=int(prediction and y>0 and row==image[y-1])
            if prediction:commands.append(f'bit {group} {[0x9b25,0x795,0xe5,0x195][template]} {desired^typical}')
            typical=desired
            if typical:continue
            for x,value in enumerate(row):
                if skip is not None and skip[y][x]:continue
                label=0
                for dx,dy in points:label=2*label+get(image,x+dx,y+dy)
                commands.append(f'bit {group} {label} {value}')
        return bytes(v&255 for point in adaptive for v in point),commands
    def refinement(self,image,reference,template,prediction=False,offset=(0,0),group='GR'):
        coding=[[0,-1],[1,-1],[-1,0],[-1,-1]] if template==0 else [[-1,-1],[0,-1],[1,-1],[-1,0]]
        other=[[0,-1],[1,-1],[-1,0],[0,0],[1,0],[-1,1],[0,1],[1,1],[-1,-1]] if template==0 else [[0,-1],[-1,0],[0,0],[1,0],[0,1],[1,1]]
        commands=[];previous=0
        for y,row in enumerate(image):
            typical=int(prediction)
            if prediction:commands.append(f'bit {group} {0x20 if template==0 else 8} {typical^previous}')
            previous=typical
            for x,value in enumerate(row):
                neighbours={get(reference,x+dx-offset[0],y+dy-offset[1]) for dy in [-1,0,1] for dx in [-1,0,1]}
                if typical and len(neighbours)==1:
                    image[y][x]=next(iter(neighbours));continue
                label=0
                for dx,dy in coding:label=2*label+get(image,x+dx,y+dy)
                for dx,dy in other:label=2*label+get(reference,x+dx-offset[0],y+dy-offset[1])
                commands.append(f'bit {group} {label} {value}')
        return commands
    def run(self):
        width,height=19,11
        for template in range(4):
            for prediction in [False,True]:
                image=[[int((x*17+y*13+x*y)%11<5) for x in range(width)] for y in range(height)]
                if prediction:image[3]=image[2][:];image[4]=image[2][:];image[8]=image[7][:]
                adaptive,commands=self.generic(image,template,prediction)
                data=info(width,height)+bytes([(template<<1)|(8 if prediction else 0)])+adaptive+self.mq(commands)[0]
                self.add(f'generic-t{template}-tp{int(prediction)}',segment(1,48,page(width,height))+segment(2,39,data)+segment(3,49),image,['generic','arithmetic',f'template{template}','prediction' if prediction else 'no-prediction'])
        image=[[int((x+y*3)%5<2) for x in range(width)] for y in range(height)]
        adaptive,commands=self.generic(image,extended=True)
        self.add('generic-extended',segment(1,48,page(width,height))+segment(2,39,info(width,height)+b'\x10'+adaptive+self.mq(commands)[0])+segment(3,49),image,['generic','extended-template'])
        for template in [0,1]:
            for prediction in [False,True]:
                reference=[[int(3<=x<=14 and 2<=y<=8) for x in range(width)] for y in range(height)]
                image=[[int((x+y)%3==0) for x in range(width)] for y in range(height)]
                at,commands=self.generic(reference);base=info(width,height,operator=4)+b'\0'+at+self.mq(commands)[0]
                commands=self.refinement(image,reference,template,prediction);ref=info(width,height,operator=4)+bytes([template|(2 if prediction else 0)])+(b'\xff'*4 if template==0 else b'')+self.mq(commands)[0]
                self.add(f'refinement-t{template}-tp{int(prediction)}',segment(1,48,page(width,height))+segment(2,36,base)+segment(3,43,ref,refs=[2])+segment(4,49),image,['generic-refinement',f'template{template}','prediction' if prediction else 'no-prediction'])
                if template==0:
                    self.add(f'refinement-page-tp{int(prediction)}',segment(1,48,page(width,height))+segment(2,39,base)+segment(3,43,ref)+segment(4,49),image,['generic-refinement','page-buffer'])
        for name, adaptive in [('moved',[[4,-1],[-2,-1],[1,-2],[-1,-2]]),('overlapping',[[-1,-1]]*4)]:
            image=[[int((x*3+y)%5<2) for x in range(width)] for y in range(height)]
            at,commands=self.generic(image,adaptive=adaptive)
            self.add('generic-adaptive-'+name,segment(1,48,page(width,height))+segment(2,39,info(width,height)+b'\0'+at+self.mq(commands)[0])+segment(3,49),image,['generic','adaptive-'+name])
        self.symbol_cases()
        self.halftone_cases()
        self.annex()
        (self.output/'manifest.json').write_text(json.dumps({'schema':1,'generator':'tools/generate_jbig2.py','mqEncoderRevision':'4553595aa094cad7d55c4efc9657ea31db23c742','cases':self.manifest},indent=2)+'\n')
    @staticmethod
    def h1(value):
        if value<16:return '0'+BITS(value,4)
        if value<272:return '10'+BITS(value-16,8)
        raise ValueError(value)
    @staticmethod
    def h2(value):
        if value is None:return '111111'
        if value<3:return ['0','10','110'][value]
        return '1110'+BITS(value-3,3)
    @staticmethod
    def h4(value):
        if value<4:return ['','0','10','110'][value]
        return '1110'+BITS(value-4,3)
    @staticmethod
    def h11(value):
        if value==1:return '0'
        if value<=3:return '10'+BITS(value-2,1)
        if value==4:return '1100'
        if value<=6:return '1101'+BITS(value-5,1)
        if value<=8:return '11100'+BITS(value-7,1)
        raise ValueError(value)
    def raw_dictionary(self,image):
        header=U16(1)+U32(1)+U32(1)
        prefix=self.h4(len(image))+self.h2(len(image[0]))+self.h2(None)+self.h1(0)
        bitmap=b''.join(PACK(''.join(str(v) for v in row)) for row in image)
        return header+PACK(prefix)+bitmap+PACK(self.h1(0)+self.h1(1))
    def plain_text(self,symbol,width,height,corner=1,transposed=False,operator=0,default=0,log_strip=0,x=0,y=0):
        target_t=(x+(len(symbol[0])-1 if corner&2 else 0)) if transposed else (y+(len(symbol)-1 if not corner&1 else 0))
        first_s=y if transposed else x
        commands=['integer 3 1',f'integer 3 {target_t//(1<<log_strip)+1}',f'integer 6 {first_s}']
        if log_strip:commands.append(f'integer 7 {target_t%(1<<log_strip)}')
        commands+=['identifier 0 0','oob 2']
        flags=(log_strip<<2)|(corner<<4)|(64 if transposed else 0)|(operator<<7)|(default<<9)
        return info(width,height)+U16(flags)+U32(1)+self.mq(commands)[0]
    def symbol_cases(self):
        symbol=[[1,0,1],[0,1,1],[1,1,0]];dictionary=self.raw_dictionary(symbol)
        table=bytes([2])+I32(3)+I32(4)+PACK('0100000')
        custom=U16(13)+U32(1)+U32(1)+PACK('0'+self.h2(3)+self.h2(None)+self.h1(0))+b''.join(PACK(''.join(str(v) for v in row)) for row in symbol)+PACK(self.h1(0)+self.h1(1))
        self.add('custom-huffman-height',segment(1,48,page(3,3))+segment(2,53,table)+segment(3,0,custom,refs=[2])+segment(4,7,self.plain_text(symbol,3,3),refs=[3])+segment(5,49),symbol,['symbols','custom-huffman','raw-collective'])
        for transposed in [False,True]:
            for corner in range(4):
                for operator in range(4):
                    image=[[1]*11 for _ in range(11)]
                    for y,row in enumerate(symbol):
                        for x,pixel in enumerate(row):image[y+4][x+4]=[1, pixel, 1^pixel, pixel][operator]
                    text=self.plain_text(symbol,11,11,corner,transposed,operator,1,2,4,4)
                    self.add(f'text-c{corner}-tr{int(transposed)}-op{operator}',segment(1,48,page(11,11))+segment(2,0,dictionary)+segment(3,7,text,refs=[2])+segment(4,49),image,['text','arithmetic','huffman-dictionary','transposition' if transposed else 'normal-direction',f'corner{corner}',f'operator{operator}','strips'])
        # Huffman-coded symbol refinement is absent from the PDF.js source port.
        refined=[[1,1,0],[0,0,1],[1,0,1]]
        for template in [0,1]:
            commands=self.refinement(refined,symbol,template);mq=self.mq(commands)[0]
            header=U16(3|(template<<12))+(bytes([255])*4 if template==0 else b'')+U32(1)+U32(1)
            prefix=self.h4(3)+self.h2(3)+self.h1(1)+'0'+'00'+self.h1(len(mq))
            refined_dictionary=header+PACK(prefix)+mq+PACK(self.h2(None)+self.h1(1)+self.h1(1))
            self.add(f'huffman-symbol-refinement-t{template}',segment(1,48,page(3,3))+segment(2,0,dictionary)+segment(3,0,refined_dictionary,refs=[2])+segment(4,7,self.plain_text(refined,3,3),refs=[3])+segment(5,49),refined,['symbols','huffman','refinement',f'template{template}'])
            # One symbol-ID code of length one, run-table RUNCODE1 = 0.
            identifiers=PACK('0000'+'0001'+'0000'*33+'0')
            flags=1|2|16|(template<<15)
            text_header=info(3,3)+U16(flags)+U16(0x1540)+(bytes([255])*4 if template==0 else b'')+U32(1)+identifiers
            prefix='00'+'00'+'0000000'+'0'+'1'+'0000'+self.h1(len(mq))
            text=text_header+PACK(prefix)+mq+PACK('01')
            self.add(f'huffman-text-refinement-t{template}',segment(1,48,page(3,3))+segment(2,0,dictionary)+segment(3,7,text,refs=[2])+segment(4,49),refined,['text','huffman','refinement',f'template{template}'])
        aggregate=[row+[0]+row for row in symbol]
        # Huffman aggregation uses fixed Annex-B tables, fixed-length IDs and RI bits.
        text_bits='00'+'00'+'0000000'+'00'+'11010'+'00'+'01'
        body=U16(0x1003)+U32(1)+U32(1)+PACK(self.h4(3)+self.h2(7)+self.h1(2)+text_bits+self.h2(None)+self.h1(1)+self.h1(1))
        self.add('huffman-symbol-aggregate',segment(1,48,page(7,3))+segment(2,0,dictionary)+segment(3,0,body,refs=[2])+segment(4,7,self.plain_text(aggregate,7,3),refs=[3])+segment(5,49),aggregate,['symbols','huffman','aggregate'])
        at,_=self.generic(symbol)
        commands=['integer 1 3','integer 4 7','integer 0 2','integer 3 1','integer 3 1','integer 6 0','identifier 1 0','integer 12 0','integer 2 2','identifier 1 0','integer 12 0','oob 2','oob 4','integer 5 1','integer 5 1']
        body=U16(0x1002)+at+U32(1)+U32(1)+self.mq(commands)[0]
        self.add('arithmetic-symbol-aggregate',segment(1,48,page(7,3))+segment(2,0,dictionary)+segment(3,0,body,refs=[2])+segment(4,7,self.plain_text(aggregate,7,3),refs=[3])+segment(5,49),aggregate,['symbols','arithmetic','aggregate'])
        # Separate MQ streams share bitmap GR statistics within one Huffman text segment.
        left=[[1,1,0],[0,0,1],[1,0,1]];right=[[0,1,1],[1,0,1],[0,1,0]]
        commands1=self.refinement(left,symbol,1);commands2=self.refinement(right,symbol,1)
        mq1,mq2=self.mq(commands1+['finish']+commands2)
        ids=PACK('0000'+'0001'+'0000'*33+'0')
        header=info(7,3)+U16(0x8013)+U16(0x1540)+U32(2)+ids
        prefix='00'+'00'+'0000000'+'0'+'1'+'0000'+self.h1(len(mq1))
        middle='11010'+'0'+'1'+'0000'+self.h1(len(mq2))
        body=header+PACK(prefix)+mq1+PACK(middle)+mq2+PACK('01')
        combined=[left[y]+[0]+right[y] for y in range(3)]
        self.add('huffman-shared-refinement-contexts',segment(1,48,page(7,3))+segment(2,0,dictionary)+segment(3,7,body,refs=[2])+segment(4,49),combined,['text','huffman','refinement','shared-contexts'])
        # Arithmetic symbol contexts retained across two independently restarted coders.
        first=[[int((x+y)%3==0) for x in range(7)] for y in range(5)]
        second=[[int((x*3+y)%5<2) for x in range(7)] for y in range(5)]
        at,bits1=self.generic(first);_,bits2=self.generic(second)
        def commands(bits):return ['integer 1 5','integer 4 7']+bits+['oob 4','integer 5 0','integer 5 1']
        mq1,mq2=self.mq(commands(bits1)+['finish']+['integer 1 5','integer 4 7']+bits2+['oob 4','integer 5 1','integer 5 1'])
        d1=U16(512)+at+U32(1)+U32(1)+mq1;d2=U16(256)+at+U32(1)+U32(1)+mq2
        self.add('retained-bitmap-contexts',segment(1,48,page(7,5))+segment(2,0,d1)+segment(3,0,d2,refs=[2])+segment(4,7,self.plain_text(second,7,5),refs=[3])+segment(5,49),second,['symbols','arithmetic','retained-contexts'])
        third=[[int((x+y*3)%5<3) for x in range(7)] for y in range(5)]
        _,bits3=self.generic(third)
        first_again,mq3=self.mq(commands(bits1)+['finish']+['integer 1 5','integer 4 7']+bits3+['oob 4','integer 5 1','integer 5 1'])
        assert first_again==mq1
        d3=U16(256)+at+U32(1)+U32(1)+mq3
        combined=[second[y]+third[y] for y in range(5)]
        data=segment(1,48,page(14,5))+segment(2,0,d1)+segment(3,0,d2,refs=[2])+segment(4,0,d3,refs=[2])+segment(5,7,self.plain_text(second,14,5),refs=[3])+segment(6,7,self.plain_text(third,14,5,x=7),refs=[4])+segment(7,49)
        self.add('retained-independent-branches',data,combined,['symbols','retained-contexts','independent-branches'])


    def halftone_cases(self):
        patterns=[[[0,1,0],[1,0,1],[0,1,0]],[[1,1,1],[1,1,1],[1,1,1]]]
        combined=[patterns[0][y]+patterns[1][y] for y in range(3)]
        for template in range(4):
            adaptive=[[-3,0]]+([[-3,-1],[2,-2],[-2,-2]] if template==0 else [])
            _,commands=self.generic(combined,template,adaptive=adaptive)
            pattern_data=bytes([template<<1,3,3])+U32(1)+self.mq(commands)[0]
            for skip_enabled in [False,True]:
                for default in [0,1]:
                    for operator in range(5):
                        gw,gh=7,4;ox=-3 if skip_enabled else -1;oy=-1
                        indices=[[int((x+y)%3==0) for x in range(gw)] for y in range(gh)]
                        skip=[[int(ox+x+3<=0 or ox+x>=7 or oy+y+3<=0 or oy+y>=5) for x in range(gw)] for y in range(gh)]
                        if skip_enabled:
                            indices=[[0 if skip[y][x] else indices[y][x] for x in range(gw)] for y in range(gh)]
                        _,commands=self.generic(indices,template,skip=skip if skip_enabled else None)
                        flags=(template<<1)|(8 if skip_enabled else 0)|(operator<<4)|(default<<7)
                        data=info(7,5)+bytes([flags])+U32(gw)+U32(gh)+I32(ox*256)+I32(oy*256)+U16(256)+U16(0)+self.mq(commands)[0]
                        image=[[default]*7 for _ in range(5)]
                        for gy in range(gh):
                            for gx in range(gw):
                                for py in range(3):
                                    for px in range(3):
                                        x,y=ox+gx+px,oy+gy+py
                                        if 0<=x<7 and 0<=y<5:
                                            a,b=image[y][x],patterns[indices[gy][gx]][py][px]
                                            image[y][x]=[a|b,a&b,a^b,1^(a^b),b][operator]
                        self.add(f'halftone-t{template}-skip{int(skip_enabled)}-op{operator}-default{default}',segment(1,48,page(7,5))+segment(2,16,pattern_data)+segment(3,23,data,refs=[2])+segment(4,49),image,['halftone','arithmetic',f'template{template}','skip' if skip_enabled else 'no-skip',f'operator{operator}',f'default{default}'])

    def annex(self):
        lines=(self.output/'annex-h.hex').read_text().splitlines();data=bytes.fromhex(''.join(line for line in lines if not line.startswith('#')));pos=13;segments=[]
        while pos<len(data):
            start=pos;n=int.from_bytes(data[pos:pos+4],'big');flags=data[pos+4];count=data[pos+5]>>5;pos+=6+count;association=data[pos];pos+=1;size=int.from_bytes(data[pos:pos+4],'big');pos+=4;segments.append((n,flags&63,association,data[start:pos+size]));pos+=size
        globals=b''.join(b for n,t,p,b in segments if p==0 and t!=51)
        hashes=['d806f2e73907d03b1defbb7afadcee5962d80a009a844d3170d8b3f8f446a2fd']*2+['e3695c570cb32d63f6eed2d33c883d11ea448e2ff334f8763051c8a055eb0f20']
        for page_number in [1,2,3]:
            local=b''.join(b for n,t,p,b in segments if p==page_number)
            expected={'width':37 if page_number==3 else 64,'height':8 if page_number==3 else 56,'samplesSha256':hashes[page_number-1]}
            self.add(f'annex-h-page{page_number}',b''.join(b for n,t,p,b in segments if p in [0,page_number] and t!=51),features=['annex-h','symbols','huffman' if page_number==1 else 'arithmetic','halftone' if page_number!=3 else 'refinement'],expected=expected)
            self.add(f'annex-h-globals{page_number}',local,features=['annex-h','globals'],globals=globals,expected=expected)

if __name__=='__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--encoder',type=pathlib.Path,required=True);parser.add_argument('--output',type=pathlib.Path,default=ROOT/'tests/Jbig2/Fixtures');args=parser.parse_args();args.output.mkdir(parents=True,exist_ok=True);Generator(args.encoder.resolve(),args.output).run()
