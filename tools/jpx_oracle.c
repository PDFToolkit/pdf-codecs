/* Test-only OpenJPEG 2.5.4 API driver. No codec implementation is embedded. */
#include <openjpeg.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <stdint.h>
static void message(const char *m, void *p) { (void)p; fputs(m,stderr); }
static void output(opj_image_t *im) {
 printf("{\"width\":%u,\"height\":%u,\"x0\":%u,\"y0\":%u,\"components\":[",im->x1-im->x0,im->y1-im->y0,im->x0,im->y0);
 for(OPJ_UINT32 c=0;c<im->numcomps;c++) { opj_image_comp_t *p=&im->comps[c];printf("%s{\"width\":%u,\"height\":%u,\"precision\":%u,\"signed\":%s,\"dx\":%u,\"dy\":%u,\"x0\":%u,\"y0\":%u,\"samples\":[",c?",":"",p->w,p->h,p->prec,p->sgnd?"true":"false",p->dx,p->dy,p->x0,p->y0);for(OPJ_UINT32 i=0;i<p->w*p->h;i++) printf("%s%d",i?",":"",p->data[i]);fputs("]}",stdout); } puts("]}");
}
int main(int argc,char **argv) {
 if(argc<3) return 2;
 OPJ_CODEC_FORMAT fmt=strstr(argv[2],".jp2")?OPJ_CODEC_JP2:OPJ_CODEC_J2K;
 if(!strcmp(argv[1],"decode")) {opj_dparameters_t p;opj_set_default_decoder_parameters(&p);opj_codec_t *co=opj_create_decompress(fmt);opj_set_error_handler(co,message,NULL);opj_set_warning_handler(co,message,NULL);opj_stream_t *st=opj_stream_create_default_file_stream(argv[2],OPJ_TRUE);opj_image_t *im=NULL;if(!st||!opj_setup_decoder(co,&p)||!opj_read_header(st,co,&im)||!opj_decode(co,st,im)||!opj_end_decompress(co,st)) return 3;output(im);opj_image_destroy(im);opj_stream_destroy(st);opj_destroy_codec(co);return 0;}
 if(argc!=15 && argc!=16) return 2;
 int bits=atoi(argv[3]),sgn=atoi(argv[4]),nc=atoi(argv[5]),mode=atoi(argv[6]),order=atoi(argv[7]),levels=atoi(argv[8]),roi=atoi(argv[9]),tile=atoi(argv[10]),origin=atoi(argv[11]),sampling=atoi(argv[12]),irreversible=atoi(argv[13]),layers=atoi(argv[14]);
 if(bits<1||bits>31||nc<1||nc>4) return 2;
 opj_image_cmptparm_t cp[4];memset(cp,0,sizeof(cp));unsigned x0=origin?3:0,y0=origin?5:0,x1=x0+(argc==16&&!strcmp(argv[15],"matrix")?129:37),y1=y0+(argc==16&&!strcmp(argv[15],"matrix")?97:29);if(argc==16&&!strcmp(argv[15],"small")){x1=x0+3;y1=y0+5;}
 for(int c=0;c<nc;c++){cp[c].dx=cp[c].dy=sampling&&c>0?2:1;cp[c].x0=(x0+cp[c].dx-1)/cp[c].dx;cp[c].y0=(y0+cp[c].dy-1)/cp[c].dy;cp[c].w=(x1+cp[c].dx-1)/cp[c].dx-cp[c].x0;cp[c].h=(y1+cp[c].dy-1)/cp[c].dy-cp[c].y0;cp[c].prec=bits;cp[c].sgnd=sgn;if(argc==16&&!strcmp(argv[15],"mixed")){cp[c].prec=bits+c;cp[c].sgnd=c%2;}}
 opj_image_t *im=opj_image_create(nc,cp,nc==1?OPJ_CLRSPC_GRAY:nc==3?OPJ_CLRSPC_SRGB:OPJ_CLRSPC_UNSPECIFIED);im->x0=x0;im->y0=y0;im->x1=x1;im->y1=y1;
 uint64_t mask=((uint64_t)1<<bits)-1;for(int c=0;c<nc;c++){opj_image_comp_t *p=&im->comps[c];mask=((uint64_t)1<<p->prec)-1;for(unsigned y=0;y<p->h;y++)for(unsigned x=0;x<p->w;x++){uint64_t v=((uint64_t)(x+1)*172317+(uint64_t)(y+1)*238171+(uint64_t)x*y*7919+c*713891)&mask;if(bits==31)v=((uint64_t)1<<30)+(v%((uint64_t)1<<26))-((uint64_t)1<<25);if(argc==16&&!strcmp(argv[15],"matrix"))v=(x*2+y*3+c*17)&mask;p->data[y*p->w+x]=(int32_t)((int64_t)v-(p->sgnd?((int64_t)1<<(p->prec-1)):0));}}
 output(im);
 opj_cparameters_t p;opj_set_default_encoder_parameters(&p);p.tcp_numlayers=layers;p.cp_disto_alloc=1;for(int i=0;i<layers;i++)p.tcp_rates[i]=i==layers-1?0:(float)(1<<(layers-i+1));p.numresolution=levels+1;p.cblockw_init=p.cblockh_init=8;p.mode=mode;p.prog_order=(OPJ_PROG_ORDER)order;p.irreversible=irreversible;p.tcp_mct=nc==3&&!sampling?1:0;
 if(roi){p.roi_compno=0;p.roi_shift=roi;}if(tile){p.tile_size_on=OPJ_TRUE;p.cp_tdx=19;p.cp_tdy=17;p.cp_tx0=origin?1:0;p.cp_ty0=origin?2:0;}p.csty=layers>1?1:0;p.res_spec=layers>1?levels+1:0;for(int i=0;i<=levels;i++)p.prcw_init[i]=p.prch_init[i]=8;
 if(argc==16&&!strcmp(argv[15],"eph"))p.csty|=4;
 if(argc==16&&!strcmp(argv[15],"sop-eph"))p.csty|=6;
 if(argc==16&&strstr(argv[15],"parts")){p.tp_on=1;p.tp_flag='R';p.csty=0;p.res_spec=0;}
 if(argc==16&&strstr(argv[15],"poc")){p.numpocs=2;for(int i=0;i<2;i++){p.POC[i].tile=1;p.POC[i].resno0=i;p.POC[i].compno0=0;p.POC[i].layno1=layers;p.POC[i].resno1=i?levels+1:1;p.POC[i].compno1=nc;p.POC[i].prg1=i?OPJ_CPRL:OPJ_LRCP;}}

 if(argc==16&&!strcmp(argv[15],"matrix")){p.tcp_rates[layers-1]=2;p.csty=0;p.res_spec=0;p.cblockw_init=p.cblockh_init=32;float matrix[9]={1,0.25f,0,0,1,0.125f,0,0,1};int32_t offsets[3]={64,32,16};if(nc!=3 || !opj_set_MCT(&p,matrix,offsets,3)) return 5;}
 opj_codec_t *co=opj_create_compress(fmt);opj_set_error_handler(co,message,NULL);opj_set_warning_handler(co,message,NULL);opj_stream_t *st=opj_stream_create_default_file_stream(argv[2],OPJ_FALSE);
 if(!st) {fputs("stream failed\n",stderr);return 4;} if(!opj_setup_encoder(co,&p,im)){fputs("setup failed\n",stderr);return 4;} if(!opj_start_compress(co,im,st)){fputs("start failed\n",stderr);return 4;} if(!opj_encode(co,st)){fputs("encode failed\n",stderr);return 4;} if(!opj_end_compress(co,st)){fputs("end failed\n",stderr);return 4;}opj_image_destroy(im);opj_stream_destroy(st);opj_destroy_codec(co);return 0;
}
