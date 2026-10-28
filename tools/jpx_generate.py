#!/usr/bin/env python3
"""Deterministic OpenJPEG and separately labelled normative JPX fixtures.

OpenJPEG is a test oracle only. The PHP decoder never loads it or invokes a process.
"""
from __future__ import annotations
import argparse, hashlib, json, math, struct, subprocess
from pathlib import Path

class JpxFixtures:
    def __init__(self, oracle: Path, output: Path):
        self.oracle, self.output = oracle, output
        self.output.mkdir(parents=True, exist_ok=True)
        self.cases = []

    def run(self, *args):
        process = subprocess.run([str(self.oracle), *map(str, args)], capture_output=True, check=True)
        return json.loads(process.stdout)

    def retain(self, name, data, expected, kind, tolerance=0, features=None):
        path = self.output / name
        path.write_bytes(data)
        expected_path = path.with_suffix(path.suffix + '.json')
        expected_path.write_text(json.dumps(expected, separators=(',', ':'))+'\n')
        self.cases.append(dict(file=name, sha256=hashlib.sha256(data).hexdigest(), bytes=len(data), expected=expected_path.name,
                               expectedSha256=hashlib.sha256(expected_path.read_bytes()).hexdigest(), oracle=kind,
                               tolerance=tolerance, features=features or []))

    def encoded(self, name, bits=8, signed=0, components=1, mode=0, order=0, levels=2, roi=0, tile=0, origin=0, sampling=0, lossy=0, layers=1, option=None):
        file = self.output / name
        source = self.run('encode', file, bits, signed, components, mode, order, levels, roi, tile, origin, sampling, lossy, layers, *([option] if option else []))
        decoded = self.run('decode', file)
        identical = source['components'] == decoded['components']
        if not lossy and not (sampling and origin):
            assert identical, f'Independent encoder did not round-trip: {name}'
        self.retain(name, file.read_bytes(), decoded, 'OpenJPEG 2.5.4 decode; lossless input comparison' if not lossy and identical else 'OpenJPEG 2.5.4 decode',
                    1 if lossy else 0, [f'precision-{bits}',f'signed-{signed}',f'block-style-{mode}',f'progression-{order}'])
        return file.read_bytes(), decoded

    @staticmethod
    def marker(code, payload): return struct.pack('>HH', code, len(payload)+2)+payload
    @staticmethod
    def box(name, payload): return struct.pack('>I4s',len(payload)+8,name.encode())+payload
    @staticmethod
    def raw(data):
        if data[:2] == b'\xffO': return data
        at=0
        while at<len(data):
            n,kind=struct.unpack_from('>I4s',data,at)
            if kind==b'jp2c':return data[at+8:at+n]
            at+=n
        raise ValueError('missing codestream')
    def extend(self, raw, flags, markers, mct=False):
        data=bytearray(raw);struct.pack_into('>H',data,6,flags)
        at=2
        while data[at:at+2]!=b'\xff\x90':
            code,size=struct.unpack_from('>HH',data,at)
            if code==0xff52 and mct:data[at+8]=2
            at+=size+2
        return bytes(data[:at])+markers+bytes(data[at:])
    def jp2(self, raw, count, depths, extra=b'', jpx=False, layer=b'', fragmented=False):
        width,height=37,29
        header=self.box('ihdr',struct.pack('>IIHBBBB',height,width,count,depths[0] if len(set(depths))==1 else 255,7,0,0))
        if len(set(depths))!=1:header+=self.box('bpcc',bytes(depths))
        header+=extra
        return self.box('jP  ',b'\r\n\x87\n')+self.box('ftyp',b'jpx \0\0\0\0jpxb' if jpx else b'jp2 \0\0\0\0jp2 ')+(self.requirements(raw,extra+layer,fragmented) if jpx else b'')+self.box('jp2h',header)+layer+self.box('jp2c',raw)
    def requirements(self, raw, metadata, fragmented):
        features=[6] if struct.unpack_from('>H',raw,6)[0]&0x8000 else [1,5]
        features += [13 if fragmented else 12,18,20,22,24,31]
        colors=[];opacity=8
        pending=[metadata]
        while pending:
            data=pending.pop();at=0
            while at<len(data):
                size,kind=struct.unpack_from('>I4s',data,at);payload=data[at+8:at+size];at+=size
                if kind in [b'jpch',b'jplh',b'cgrp']:pending.append(payload)
                elif kind==b'colr':
                    method=payload[0]
                    if method in [2,3]:colors.append(43 if method==2 else 44)
                    elif method==1:
                        enum=struct.unpack_from('>I',payload,3)[0];colors.append({16:45,17:46,12:55,14:57 if len(payload)>7 else 56}.get(enum,45))
                elif kind==b'pclr':features.append(42)
                elif kind==b'opct':opacity=[9,10,11][payload[0]]
                elif kind==b'cdef':
                    for i in range(struct.unpack_from('>H',payload)[0]):
                        typ=struct.unpack_from('>H',payload,4+6*i)[0]
                        if typ in [1,2]:opacity=8+typ
        features.append(opacity);features=list(dict.fromkeys(features));colors=list(dict.fromkeys(colors or [46]))
        # Colour alternatives are OR-ed into one requirement bit; all other
        # feature groups are AND-ed. No vendor feature or external resource.
        entries=[(feature,1<<i)for i,feature in enumerate(features)]
        color_mask=1<<len(features);entries += [(feature,color_mask)for feature in colors]
        mask=(color_mask<<1)-1
        payload=b'\4'+struct.pack('>IIH',mask,mask,len(entries))+b''.join(struct.pack('>HI',feature,value)for feature,value in entries)+b'\0\0'
        return self.box('rreq',payload)
    def main(self):
        for bits in [1,2,4,8,12,16,24,31]:
            for signed in [0,1]:self.encoded(f'precision-{bits}-signed-{signed}.jp2',bits=bits,signed=signed,levels=0 if bits==31 else 2)
        for mode in [1,2,4,8,16,32,63]:self.encoded(f'block-style-{mode}.j2k',mode=mode)
        for order in range(5):self.encoded(f'progression-{order}.j2k',order=order,tile=1,layers=3)
        self.encoded('odd-origin.j2k',tile=1,origin=1)
        self.encoded('small-odd-origin.j2k',origin=1,levels=1,option='small')
        self.encoded('sop-eph.j2k',layers=3,option='sop-eph')
        self.encoded('tile-parts.j2k',layers=3,option='parts')
        self.encoded('poc.j2k',layers=3,option='poc')
        raw=(self.output/'tile-parts.j2k').read_bytes();expected=json.loads((self.output/'tile-parts.j2k.json').read_text())
        first=raw.index(b'\xff\x90');second=first+struct.unpack_from('>I',raw,first+6)[0]
        marker=self.marker(0xff5f,struct.pack('>BBHBBB',0,0,3,3,1,0))
        tile=bytearray(raw[second:]);size=struct.unpack_from('>I',tile,6)[0];struct.pack_into('>I',tile,6,size+len(marker));tile=tile[:12]+marker+tile[12:]
        self.retain('poc-tile-parts.j2k',raw[:second]+tile,expected,'Normative identity POC applied in a later tile part; original decoded samples',features=['POC','tile-parts'])
        self.encoded('roi-12.j2k',roi=12)
        # OpenJPEG's decoder cannot handle all 255-bit ROI shifts; the encoder vector
        # is checked separately against the original samples, never labelled decode.
        file=self.output/'roi-255.j2k';source=self.run('encode',file,8,0,1,0,0,2,255,0,0,0,0,1)
        self.retain(file.name,file.read_bytes(),source,'OpenJPEG 2.5.4 encode; original samples',features=['roi-255'])
        self.encoded('rgb-reversible.j2k',components=3)
        self.encoded('rgb-8.jp2',components=3)
        self.encoded('rgb-16.jp2',bits=16,components=3)
        self.encoded('rgb-irreversible.j2k',components=3,lossy=1)
        raw_lossy,base_lossy=self.encoded('gray-irreversible.j2k',lossy=1)
        at=2
        while raw_lossy[at:at+2]!=b'\xff\x5c':at+=struct.unpack_from('>H',raw_lossy,at+2)[0]+2
        size=struct.unpack_from('>H',raw_lossy,at+2)[0];payload=raw_lossy[at+4:at+size+2]
        derived=raw_lossy[:at]+self.marker(0xff5c,bytes([(payload[0]&0xe0)|1])+payload[1:3])+raw_lossy[at+size+2:]
        path=self.output/'scalar-derived.j2k';path.write_bytes(derived)
        self.retain(path.name,derived,self.run('decode',path),'OpenJPEG 2.5.4 decode; normative scalar-derived quantization declaration',1,['scalar-derived','9/7'])
        self.encoded('mixed-component-depths.jp2',components=4,option='mixed')
        self.encoded('subsampled-odd-origin.j2k',components=3,sampling=1,origin=1,tile=1,order=2,layers=3)
        raw,base=self.encoded('four-components.j2k',components=4)
        self.matrix(raw,base)
        self.nonlinear_overrides(raw,base)
        self.overrides(raw,base)
        self.forward_markers(raw,base)
        gray=self.raw((self.output/'precision-8-signed-0.jp2').read_bytes())
        expected=json.loads((self.output/'precision-8-signed-0.jp2.json').read_text())
        self.nonlinearity(gray,expected)
        signed=self.raw((self.output/'precision-8-signed-1.jp2').read_bytes())
        signed_expected=json.loads((self.output/'precision-8-signed-1.jp2.json').read_text())
        self.nonlinearity(signed,signed_expected,True)
        self.high_precision()
        self.packed_packets()
        self.containers(gray,expected,raw,base)
        self.output.joinpath('manifest.json').write_text(json.dumps({'schemaVersion':1,'openjpeg':{'version':'2.5.4','revision':'6c4a29b00211eb0430fa0e5e890f1ce5c80f409f'},'iccFixture':{'file':'../jpx-gray.icc','sha256':hashlib.sha256(Path(__file__).resolve().parents[1].joinpath('tests/Fixtures/jpx-gray.icc').read_bytes()).hexdigest(),'generator':'LittleCMS cmsCreateGrayProfile, D50 xy 0.3457/0.3585, gamma2.2; creation date fixed 2026-10-28; no third-party profile'},'cases':self.cases},indent=2)+'\n')
    def forward_markers(self, raw, expected):
        cod=raw.index(b'\xff\x52');poc=self.marker(0xff5f,struct.pack('>BBHBBB',0,0,1,3,4,0))
        self.retain('poc-before-cod.j2k',raw[:cod]+poc+raw[cod:],expected,'Normative T.800 A.3 functional marker order independent of COD',features=['POC','header-order'])
        marker=self.marker(0xff65,b'future extension bytes')+b'\xff\x30'
        sot=raw.index(b'\xff\x90')
        self.retain('unknown-main-markers.j2k',raw[:sot]+marker+raw[sot:],expected,'Normative T.800 A.1 unknown marker discard without changing packet bytes',features=['unknown-marker','reserved-marker'])
        tile=bytearray(raw[sot:]);size=struct.unpack_from('>I',tile,6)[0];struct.pack_into('>I',tile,6,size+len(marker));tile=tile[:12]+marker+tile[12:]
        self.retain('unknown-tile-markers.j2k',raw[:sot]+tile,expected,'Normative T.800 A.1 unknown tile-header marker discard',features=['unknown-marker','reserved-marker'])
    def overrides(self, raw, expected):
        at=2;cod=qcd=None
        while raw[at:at+2]!=b'\xff\x90':
            code,size=struct.unpack_from('>HH',raw,at)
            if code==0xff52:cod=raw[at+4:at+2+size]
            if code==0xff5c:qcd=raw[at+4:at+2+size]
            at+=size+2
        sot=at
        # Tile COC/QCC must dominate tile COD/QCD regardless of byte order.
        coc=b''.join(self.marker(0xff53,bytes([c,cod[0]&1])+cod[5:])for c in range(4))
        qcc=b''.join(self.marker(0xff5d,bytes([c])+qcd)for c in range(4))
        badcod=bytearray(cod);badcod[8]|=32
        badqcd=bytearray(qcd);badqcd[0]+=32
        default=self.marker(0xff52,badcod)+self.marker(0xff5c,badqcd)
        for order,markers in [('component-first',coc+qcc+default),('default-first',default+coc+qcc)]:
            tile=bytearray(raw[sot:]);size=struct.unpack_from('>I',tile,6)[0];struct.pack_into('>I',tile,6,size+len(markers));tile=tile[:12]+markers+tile[12:]
            self.retain(f'override-{order}.j2k',raw[:sot]+tile,expected,'Normative T.800 A.6.1/A.6.4 override precedence; original decoded samples',features=['COC','QCC','tile-header-order'])
        badcoc=b''.join(self.marker(0xff53,bytes([c,cod[0]&1])+badcod[5:])for c in range(4))
        badqcc=b''.join(self.marker(0xff5d,bytes([c])+badqcd)for c in range(4))
        markers=self.marker(0xff52,cod)+self.marker(0xff5c,qcd)
        tile=bytearray(raw[sot:]);size=struct.unpack_from('>I',tile,6)[0];struct.pack_into('>I',tile,6,size+len(markers));tile=tile[:12]+markers+tile[12:]
        self.retain('override-main-components.j2k',raw[:sot]+badcoc+badqcc+tile,expected,'Normative T.800 A.6.1/A.6.4 tile defaults override main components',features=['COC','QCC','inheritance'])
    def matrix(self, raw, base):
        matrix=[1,.25,0,0,0,1,.5,0,0,0,1,-.125];offsets=[128,128,128]
        marker=self.marker(0xff78,struct.pack('>H',0x8003)+b'\x07')
        marker+=self.marker(0xff74,struct.pack('>HHH',0,0x0901,0)+struct.pack('>12f',*matrix))
        marker+=self.marker(0xff74,struct.pack('>HHH',0,0x0e02,0)+struct.pack('>3d',*offsets))
        collection=struct.pack('>H',1)+b'\1'+struct.pack('>H',4)+bytes(range(4))+struct.pack('>H',3)+bytes(range(3))+b'\0\2\1'
        marker+=self.marker(0xff75,struct.pack('>HBH',0,0,0)+collection)
        marker+=self.marker(0xff77,b'\1\0')
        expected=json.loads(json.dumps(base));expected['components']=expected['components'][:3]
        for row,plane in enumerate(expected['components']):
            plane['samples']=[max(0,min(255,math.floor(offsets[row]+sum(matrix[row*4+c]*(base['components'][c]['samples'][i]-128) for c in range(4))+.5)))for i in range(37*29)]
        self.retain('matrix-baseline.j2k',self.extend(raw,0x8100,marker,True),expected,'Normative T.801 J.3.1.1.1 and Cor.4; independent Python matrix',features=['MCT','MCC-index-zero','MCO','CBD','float32','float64'])
        self.retain('matrix-baseline.jpx',self.jp2(self.extend(raw,0x8100,marker,True),3,[7]*3,self.box('colr',b'\1\0\1'+struct.pack('>I',16)),jpx=True),expected,'Normative JPX baseline container and independent matrix equation',features=['MCT','JPX','CBD'])
        integer=[1,0,0,0,0,1,0,0,0,0,1,0]
        marker=self.marker(0xff78,struct.pack('>H',0x8003)+b'\x07')
        marker+=self.marker(0xff74,struct.pack('>HHH',0,0x0101,0)+struct.pack('>12h',*integer))
        marker+=self.marker(0xff74,struct.pack('>HHH',0,0x0602,0)+struct.pack('>3i',128,128,128))
        marker+=self.marker(0xff75,struct.pack('>HBH',0,0,0)+collection)+self.marker(0xff77,b'\1\0')
        expected=json.loads(json.dumps(base));expected['components']=expected['components'][:3]
        self.retain('matrix-integer.j2k',self.extend(raw,0x8100,marker,True),expected,'Normative T.801 J.3.1.1.1 identity matrix with integer arrays',features=['MCT','int16','int32'])
    def nonlinear_overrides(self, raw, base):
        gamma=b''.join(bytes([int(v)])+struct.pack('>H',round((v-int(v))*65535))for v in [.5,1,0,1,0])
        default=self.marker(0xff76,struct.pack('>HBB',65535,7,1)+gamma)
        component=self.marker(0xff76,struct.pack('>HBB',0,7,0))
        expected=json.loads(json.dumps(base));exponent=round(.5*65535)/65535
        for plane in expected['components'][1:]:plane['samples']=[math.floor(255*(v/255)**(1/exponent)+.5)for v in plane['samples']]
        data=bytearray(raw);struct.pack_into('>H',data,6,0x8200);at=data.index(b'\xff\x90')
        for name,markers in [('component-first',component+default),('default-first',default+component)]:
            tile=bytearray(data[at:]);size=struct.unpack_from('>I',tile,6)[0];struct.pack_into('>I',tile,6,size+len(markers));tile=tile[:12]+markers+tile[12:]
            self.retain(f'nonlinearity-override-{name}.j2k',bytes(data[:at])+tile,expected,'Normative T.801 A.3.10 tile non-linearity precedence',features=['NLT','component-override','tile-header-order'])
    def nonlinearity(self, raw, base, signed=False):
        gamma=[.5,1,0,1,0]
        packed=b''.join(bytes([int(v)])+struct.pack('>H',round((v-int(v))*65535)) for v in gamma)
        e=round(.5*65535)/65535
        for name,typ,payload,formula in [('gamma',1,packed,lambda v:255*(v/255)**(1/e)),('lut',2,struct.pack('>HIIB',2,0,0xffffffff,8)+bytes([255,64,0]),lambda v: (255+(v/127.5)*(64-255)) if v<=127.5 else 64+((v-127.5)/127.5)*(0-64))]:
            marker=self.marker(0xff76,struct.pack('>HBB',65535,135 if signed else 7,typ)+payload)
            expected=json.loads(json.dumps(base));expected['components'][0]['samples']=[max(-128 if signed else 0,min(127 if signed else 255,math.floor(((-1 if v<0 else 1)*formula(abs(v)) if signed and typ==1 else formula(v+128)-128 if signed else formula(v))+.5)))for v in base['components'][0]['samples']]
            self.retain(f'nonlinearity-{name}{"-signed" if signed else ""}.j2k',self.extend(raw,0x8200,marker),expected,'Normative T.801 K.2 and Cor.4; independent Python scalar equation',features=['NLT',name])
    def high_precision(self):
        raw,base=self.encoded('precision-seed.j2k',bits=8,signed=1,levels=0)
        for bits in range(32,39):
            for signed in [0,1]:
                data=bytearray(raw);data[42]=(bits-1)|(128 if signed else 0)
                target=bits-1;epsilon=min(31,target);guard=target-epsilon+1;at=2
                while data[at:at+2]!=b'\xff\x90':
                    code,size=struct.unpack_from('>HH',data,at)
                    if code==0xff5c:data[at+4]=guard<<5;data[at+5]=epsilon<<3
                    at+=size+2
                scale=1<<(target-9);offset=0 if signed else 1<<(bits-1)
                expected=json.loads(json.dumps(base));plane=expected['components'][0];plane['precision']=bits;plane['signed']=bool(signed)
                plane['samples']=[offset+(v*scale+(scale//2 if v>0 else -scale//2 if v<0 else 0))for v in base['components'][0]['samples']]
                self.retain(f'normative-precision-{bits}-signed-{signed}.j2k',bytes(data),expected,'Normative T.800 E-1/E-2/E-8 (r=0.5) and G DC shift; independent Python integers',features=[f'precision-{bits}','progressive-magnitude','no-DWT'])
    def packed_packets(self):
        file=self.output/'packet-header-seed.j2k';source=self.run('encode',file,8,0,1,0,0,0,0,0,0,0,0,1,'eph');raw=file.read_bytes();expected=self.run('decode',file)
        self.retain(file.name,raw,expected,'OpenJPEG 2.5.4 decode',features=['EPH'])
        sot=raw.index(b'\xff\x90');sod=sot+12;assert raw[sod:sod+2]==b'\xff\x93';eph=raw.index(b'\xff\x92',sod+2);header=raw[sod+2:eph+2];body=raw[eph+2:-2]
        for kind in ['PPT','PPM']:
            marker=self.marker(0xff61 if kind=='PPT' else 0xff60,b'\0'+(b'' if kind=='PPT' else struct.pack('>I',len(header)))+header)
            tile=bytearray(raw[sot:sot+12]);tile+=marker if kind=='PPT' else b'';tile+=b'\xff\x93'+body;struct.pack_into('>I',tile,6,len(tile))
            data=raw[:sot]+(marker if kind=='PPM' else b'')+bytes(tile)+b'\xff\xd9'
            self.retain(f'packed-{kind.lower()}.j2k',data,expected,'Normative packet-header relocation of an independently encoded codestream',features=[kind,'EPH'])
            payload=(b'' if kind=='PPT' else struct.pack('>I',len(header)))+header
            markers=self.marker(0xff61 if kind=='PPT' else 0xff60,b'\0'+payload[:2])+self.marker(0xff61 if kind=='PPT' else 0xff60,b'\1'+payload[2:])
            tile=bytearray(raw[sot:sot+12]);tile+=markers if kind=='PPT' else b'';tile+=b'\xff\x93'+body;struct.pack_into('>I',tile,6,len(tile))
            data=raw[:sot]+(markers if kind=='PPM' else b'')+bytes(tile)+b'\xff\xd9'
            self.retain(f'packed-{kind.lower()}-split.j2k',data,expected,'Normative split packed-header marker segments',features=[kind,'EPH','split-marker'])
    def containers(self, gray, expected, raw4, base4):
        icc=Path(__file__).resolve().parents[1].joinpath('tests/Fixtures/jpx-gray.icc').read_bytes()
        self.retain('icc-gray.jp2',self.jp2(gray,1,[7],self.box('colr',b'\2\0\0'+icc)),expected,'Exact retained LittleCMS gray profile plus original decoded samples',features=['ICC','colr-method-2'])
        self.retain('cmyk.jpx',self.jp2(raw4,4,[7]*4,self.box('colr',b'\1\0\1'+struct.pack('>I',12)),jpx=True),base4,'Native CMYK planes and exact enumerated colour declaration',features=['CMYK','EnumCS-12'])
        color=self.box('colr',b'\1\0\0'+struct.pack('>I',16))
        entries=bytes(v for i in range(256) for v in (i,255-i,(i*3)%256))
        palette=self.box('pclr',struct.pack('>HB',256,3)+bytes([7,7,7])+entries)
        mapping=self.box('cmap',b''.join(struct.pack('>HBB',0,1,c)for c in range(3)))
        out=json.loads(json.dumps(expected));out['components']=[json.loads(json.dumps(expected['components'][0]))for _ in range(3)]
        for c,plane in enumerate(out['components']):plane['samples']=[(v,255-v,(v*3)%256)[c]for v in expected['components'][0]['samples']]
        self.retain('palette.jp2',self.jp2(gray,1,[7],color+palette+mapping),out,'Normative JP2 palette mapping, independently expanded in Python',features=['pclr','cmap'])
        default_palette=self.box('pclr',struct.pack('>HB',256,1)+b'\7'+bytes(256))
        default_mapping=self.box('cmap',struct.pack('>HBB',0,1,0))
        self.retain('codestream-header-palette.jpx',self.jp2(gray,1,[7],self.box('colr',b'\1\0\1'+struct.pack('>I',16))+default_palette+default_mapping,jpx=True,layer=self.box('jpch',palette+mapping)),out,'Normative JPX codestream header replaces palette and component mapping defaults',features=['jpch','pclr','cmap','inheritance'])
        for alpha in [1,2]:
            defs=self.box('cdef',struct.pack('>H',4)+b''.join(struct.pack('>HHH',c,0,c+1)for c in range(3))+struct.pack('>HHH',3,alpha,0))
            out=json.loads(json.dumps(base4));out['components'][3]['alpha']='unassociated' if alpha==1 else 'associated'
            self.retain(f'alpha-{alpha}.jp2',self.jp2(raw4,4,[7]*4,color+defs),out,'Normative cdef alpha association',features=['cdef',f'alpha-{alpha}'])
        defaults=self.box('colr',b'\1\0\1'+struct.pack('>I',12))+self.box('cdef',struct.pack('>H',4)+b''.join(struct.pack('>HHH',c,0,c+1)for c in range(4)))
        specific=self.box('cgrp',self.box('colr',b'\1\0\1'+struct.pack('>I',16)))+self.box('opct',b'\0')
        alpha_expected=json.loads(json.dumps(base4));alpha_expected['components'][3]['alpha']='unassociated'
        self.retain('layer-opacity-override.jpx',self.jp2(raw4,4,[7]*4,defaults,jpx=True,layer=self.box('jplh',specific)),alpha_expected,'Normative JPX layer opacity ignores default channel definitions',features=['jplh','opct','cdef','cgrp','inheritance'])
        for kind in [0,1]:
            out=json.loads(json.dumps(base4));out['components'][3]['alpha']='unassociated' if kind==0 else 'associated'
            self.retain(f'opacity-{kind}.jpx',self.jp2(raw4,4,[7]*4,self.box('colr',b'\1\0\1'+struct.pack('>I',16)),jpx=True,layer=self.box('jplh',self.box('opct',bytes([kind])))),out,'Normative JPX opacity-channel declaration',features=['opct',f'opacity-{kind}'])
        self.retain('chroma-key.jpx',self.jp2(raw4,4,[7]*4,self.box('colr',b'\1\0\1'+struct.pack('>I',16)),jpx=True,layer=self.box('jplh',self.box('opct',bytes([2,4,1,2,3,4])))),base4,'Native chroma-key metadata retained without changing colour samples',features=['opct','chroma-key'])
        reorder=self.box('cdef',struct.pack('>H',4)+b''.join(struct.pack('>HHH',c,0,3-c)for c in range(3))+struct.pack('>HHH',3,1,0))
        out=json.loads(json.dumps(base4));out['components']=list(reversed(out['components'][:3]))+[out['components'][3]];out['components'][3]['alpha']='unassociated'
        self.retain('channel-order.jp2',self.jp2(raw4,4,[7]*4,color+reorder),out,'Normative cdef colour associations and retained original channel numbers',features=['cdef','channel-reorder'])
        lab=self.box('colr',b'\1\x05\x01'+struct.pack('>8I',14,100,0,170,128,200,96,0x443530))
        fallback=self.box('colr',b'\1\x01\x02'+struct.pack('>I',16))
        self.retain('color-alternatives.jpx',self.jp2(raw4,4,[7]*4,lab+fallback,jpx=True),base4,'Normative JPX colr priorities and exact EP',features=['colr-alternatives','CIELab','EP'])
        # Internal fragmentation is byte-for-byte the same codestream, split across
        # two consecutive ranges in one mdat; no external fetch or new coding.
        prefix=self.jp2(gray,1,[7],self.box('colr',b'\1\0\1'+struct.pack('>I',17)),jpx=True,fragmented=True)
        prefix=prefix[:prefix.index(b'jp2c')-4]
        flst_size=8+2+2*14;ftbl_size=8+flst_size;offset=len(prefix)+ftbl_size+8;split=len(gray)//2
        flst=self.box('flst',struct.pack('>H',2)+struct.pack('>QIH',offset,split,0)+struct.pack('>QIH',offset+split,len(gray)-split,0))
        self.retain('internal-fragments.jpx',prefix+self.box('ftbl',flst)+self.box('mdat',gray),expected,'Identity of internal concatenated codestream; original OpenJPEG decoded samples',features=['ftbl','flst','mdat'])
        contents=b'\1\0\1'+struct.pack('>I',17)
        base=self.jp2(gray,1,[7],b'',jpx=True)
        # jplh/cref/Rtyp/flst/one record, then mdat contents.
        size=8+8+4+8+2+14;offset=len(base)+size+8
        reference=self.box('cref',b'colr'+self.box('flst',struct.pack('>HQIH',1,offset,len(contents),0)))
        data=base+self.box('jplh',reference)+self.box('mdat',contents)
        self.retain('internal-cross-reference.jpx',data,expected,'Normative T.801 M.11.3.2 internal colour-box contents reference',features=['cref','flst','colr'])

if __name__=='__main__':
    parser=argparse.ArgumentParser();parser.add_argument('--oracle',type=Path,required=True);parser.add_argument('--output',type=Path,required=True);args=parser.parse_args();JpxFixtures(args.oracle.resolve(),args.output.resolve()).main()
