"""Draw hero images for news posts from stories.json. See README.md."""
import base64
import json
import math
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))


def font(name, package, weight):
    path = f'{HERE}/node_modules/@fontsource/{package}/files/{package}-latin-{weight}-normal.woff2'
    data = base64.b64encode(open(path, 'rb').read()).decode()
    return f'@font-face{{font-family:"{name}";font-weight:{weight};src:url(data:font/woff2;base64,{data})}}'


FONTS = [('Oswald', 'oswald', 400), ('Oswald', 'oswald', 600), ('SSerif', 'source-serif-4', 400),
         ('SSerif', 'source-serif-4', 700), ('SSerif', 'source-serif-4', 900), ('Black', 'unifrakturcook', 700)]
CSS = '*{box-sizing:border-box}html,body{margin:0}body{width:1600px;height:900px;overflow:hidden;position:relative}'

def palm(x,y,h,s=1,trunk='#5b4a3c',leaf='#2f5d50'):
    t=y-h
    o=f'<path d="M{x-7*s} {y} Q{x-2*s} {y-h/2} {x+8*s} {t} L{x+16*s} {t} Q{x+10*s} {y-h/2} {x+9*s} {y}Z" fill="{trunk}"/>'
    cx,cy=x+12*s,t
    for dx,dy,b in [(-95,25,-55),(-75,-35,-60),(-25,-70,-40),(35,-68,-38),(80,-32,-58),(98,28,-52),(-60,65,-10),(62,68,-10)]:
        ex,ey=cx+dx*s,cy+dy*s; mx,my=cx+dx*.5*s,cy+(dy*.5+b*.6)*s
        o+=f'<path d="M{cx} {cy} Q{mx} {my-10*s} {ex} {ey} Q{mx} {my+26*s} {cx} {cy+8*s}Z" fill="{leaf}"/>'
    return o
def sky(a='#f7e3bd',b='#f2c98d',rays='#f9edd0',sun='#e2894b',sx=1120,sy=360):
    o=f'<rect x="-300" y="-300" width="2300" height="1500" fill="{b}"/>'
    for i in range(0,36,2):
        p=[(sx+2200*math.cos(math.radians(k)),sy+2200*math.sin(math.radians(k))) for k in (i*10,i*10+10)]
        o+=f'<path d="M{sx} {sy}L{p[0][0]:.0f} {p[0][1]:.0f}L{p[1][0]:.0f} {p[1][1]:.0f}Z" fill="{a}"/>'
    return o+f'<circle cx="{sx}" cy="{sy}" r="120" fill="{rays}"/><circle cx="{sx}" cy="{sy}" r="92" fill="{sun}"/>'
def ground():
    return '''<path d="M-300 520 Q-150 540 0 500 Q200 400 420 455 T860 420 T1260 450 T1600 400L2000 450V900H-300Z" fill="#7fa3a0"/>
<path d="M-300 570 L0 560 Q260 480 560 530 T1100 500 T1600 520L2000 540V900H-300Z" fill="#4f7f7a"/>
<rect x="-300" y="640" width="2300" height="260" fill="#8aa35e"/><path d="M-300 640H2000V662H-300Z" fill="#6f8a49"/>
<rect x="-300" y="765" width="2300" height="85" fill="#e6dac0"/><path d="M-300 765H2000V773H-300Z" fill="#c9bb9c"/>'''+''.join(f'<path d="M{x} 773l-22 77h5l22 -77Z" fill="#c9bb9c"/>' for x in range(-110,1950,230))+'<rect x="-300" y="850" width="2300" height="350" fill="#54606b"/>'
def house():
    w=lambda x,y,W,H:f'<rect x="{x-8}" y="{y-8}" width="{W+16}" height="{H+16}" fill="#fff8e8"/><rect x="{x}" y="{y}" width="{W}" height="{H}" fill="#2b4c7e"/><path d="M{x} {y+H}L{x+W*.6} {y}H{x+W}V{y+H*.25}L{x+W*.35} {y+H}Z" fill="#4a72a8"/><path d="M{x+W/2-3} {y}h6v{H}h-6zM{x} {y+H/2-3}h{W}v6h-{W}z" fill="#fff8e8"/>'
    return f'''<rect x="1235" y="300" width="58" height="140" fill="#a8461a"/><rect x="1227" y="292" width="74" height="18" fill="#7d3212"/>
<rect x="790" y="470" width="600" height="215" fill="#f3e2c0"/>
<path d="M740 482L850 350H1330L1440 482Z" fill="#1f4e79"/><path d="M740 482H1440V498H740Z" fill="#163a5c"/>
<rect x="830" y="500" width="290" height="185" fill="#fbf0d6"/><path d="M795 505L975 365L1155 505Z" fill="#fbf0d6"/><path d="M775 512L975 352L1175 512L1160 528L975 382L790 528Z" fill="#c2541f"/>
<rect x="950" y="432" width="50" height="50" rx="25" fill="#2b4c7e" stroke="#fff8e8" stroke-width="7"/>
{w(868,560,90,80)}<rect x="1012" y="550" width="78" height="135" fill="#c2541f"/><rect x="1024" y="563" width="54" height="42" fill="#f2c98d"/><circle cx="1078" cy="625" r="5" fill="#fbf0d6"/>
{w(1190,545,140,85)}<rect x="990" y="685" width="122" height="14" fill="#c9bb9c"/><path d="M1000 699H1102L1135 765H985Z" fill="#e6dac0"/>
<g fill="#3f6b45"><circle cx="1185" cy="672" r="26"/><circle cx="1230" cy="664" r="32"/><circle cx="1282" cy="668" r="28"/><circle cx="1330" cy="664" r="33"/><circle cx="1376" cy="672" r="25"/><circle cx="840" cy="674" r="24"/><circle cx="805" cy="668" r="30"/></g>'''
def sign(x=1290,y=590):
    return f'<rect x="{x}" y="{y}" width="12" height="118" fill="#fff8e8"/><rect x="{x}" y="{y}" width="150" height="10" fill="#fff8e8"/><rect x="{x+22}" y="{y+18}" width="126" height="84" fill="#c2541f" stroke="#fff8e8" stroke-width="5"/><text x="{x+85}" y="{y+54}" font-family="Oswald" font-weight="600" font-size="27" fill="#fff" text-anchor="middle">FOR SALE</text><text x="{x+85}" y="{y+86}" font-family="Oswald" font-weight="600" font-size="23" fill="#fff" text-anchor="middle">BY OWNER</text>'
def condo():
    o='<rect x="760" y="215" width="640" height="475" fill="#f3e2c0"/><rect x="740" y="195" width="680" height="30" fill="#c2541f"/><rect x="740" y="225" width="680" height="8" fill="#7d3212"/><rect x="1010" y="233" width="140" height="457" fill="#e5c992"/>'
    for r in range(3):
        y=262+r*142
        for i,x in enumerate((800,908,1186,1294)):
            hot=(r==1 and i==0)
            o+=f'<rect x="{x-7}" y="{y-7}" width="82" height="99" fill="#fff8e8"/><rect x="{x}" y="{y}" width="68" height="85" fill="{"#f2a65a" if (r+i)%5==1 else "#2b4c7e"}"/><path d="M{x} {y+85}L{x+45} {y}H{x+68}V{y+15}L{x+24} {y+85}Z" fill="#ffffff" opacity=".18"/><rect x="{x}" y="{y+40}" width="68" height="6" fill="#fff8e8"/>'
            if (r,i) in ((0,1),(1,0),(1,3),(2,2)):
                o+=f'<rect x="{x-3}" y="{y+50}" width="74" height="42" fill="#dfe6ea"/><rect x="{x-3}" y="{y+84}" width="74" height="10" fill="#9fb0b8"/>'+''.join(f'<rect x="{x+5}" y="{y+57+k*8}" width="40" height="4" fill="#6f838d"/>' for k in range(3))+f'<circle cx="{x+58}" cy="{y+67}" r="6" fill="#c2541f"/>'
        if r<2:
            o+=f'<rect x="1038" y="{y-7}" width="84" height="92" fill="#2b4c7e"/><path d="M1020 {y+85}h120v8h-120zM1020 {y+42}h120v7h-120z" fill="#1f4e79"/>'+''.join(f'<rect x="{1022+k*14.4:.0f}" y="{y+42}" width="4" height="46" fill="#1f4e79"/>' for k in range(9))
    o+='<rect x="1000" y="540" width="160" height="16" fill="#1f4e79"/><rect x="1034" y="566" width="92" height="124" fill="#c2541f"/><rect x="1044" y="577" width="33" height="113" fill="#2b4c7e"/><rect x="1083" y="577" width="33" height="113" fill="#2b4c7e"/><path d="M1034 690H1126L1155 765H1005Z" fill="#e6dac0"/><g fill="#3f6b45">'
    for x in list(range(775,1000,42))+list(range(1185,1400,42)): o+=f'<circle cx="{x}" cy="676" r="27"/>'
    return o+'</g>'
def small(inner, x, scale, roof='#1f4e79', wall='#f3e2c0', ground_y=700):
    """A house or building shrunk to sit at x, standing on the lawn at ground_y."""
    art = inner.replace('#1f4e79', roof).replace('#f3e2c0', wall)
    return f'<g transform="translate({x} {ground_y - 700 * scale}) scale({scale}) translate(-740 0)">{art}</g>'
def skyline():
    towers = [(1010,365,44),(1060,330,52),(1118,350,40),(1164,308,56),(1226,340,46),(1278,322,50),(1334,360,44)]
    return ''.join(f'<rect x="{x}" y="{y}" width="{w}" height="{520-y}" fill="#5f8a93"/>' for x,y,w in towers) + '<path d="M1186 308h12l-6 -40z" fill="#5f8a93"/>'
def scene_house():
    return sky(sx=560,sy=300)+ground()+palm(705,690,390,1.15)+palm(1480,700,470,1.3)+house()+sign(792,648)
def scene_condo():
    return sky(sx=560,sy=280)+ground()+palm(690,700,430,1.2)+palm(1490,705,520,1.35)+condo()
def scene_street():
    return (sky(sx=890,sy=365)+skyline()+ground()+palm(712,690,330,1)+palm(1452,695,400,1.1)
        +small(house(),702,.52)+small(house(),1088,.52,'#3f6b45','#f2c98d')+sign(1290,596))
def scene_billboard(top, bottom):
    return (sky(sx=560,sy=280)+ground()+palm(1490,700,440,1.2)+small(house(),700,.72)
        +'<rect x="1150" y="470" width="16" height="250" fill="#163a5c"/><rect x="1370" y="470" width="16" height="250" fill="#163a5c"/>'
        +'<rect x="1050" y="205" width="436" height="282" fill="#163a5c"/><rect x="1064" y="219" width="408" height="254" fill="#fff8e8"/><rect x="1064" y="219" width="408" height="78" fill="#c2541f"/>'
        +f'<text x="1268" y="276" text-anchor="middle" font-family="Oswald" font-weight="600" font-size="46" letter-spacing="3" fill="#fff8e8">{top}</text>'
        +f'<text x="1268" y="422" text-anchor="middle" font-family="Oswald" font-weight="600" font-size="98" fill="#1f3a5f">{bottom}</text>')
def scene_coast():
    """A house being rebuilt on a bluff above the ocean."""
    studs = ''.join(f'<rect x="{x}" y="430" width="13" height="250" fill="#d9a05b"/>' for x in range(820,1300,58))
    rafters = ''.join(f'<path d="M{x} 430L{x+60} 300h14L{x+14} 430Z" fill="#b97a35"/>' for x in range(810,1260,64))
    waves = ''.join(f'<path d="M{x} {y}q30 -14 60 0t60 0" fill="none" stroke="#a9cdd0" stroke-width="5"/>' for x,y in [(40,540),(250,585),(470,530),(620,600),(1360,535),(1480,590)])
    return (sky(sx=560,sy=330)+'<rect x="-300" y="490" width="2300" height="410" fill="#3f7f8f"/><rect x="-300" y="490" width="2300" height="10" fill="#6fa6b0"/>'+waves
        +'<path d="M1600 330Q1480 350 1400 430T1240 500H2000V330Z" fill="#7fa3a0"/>'
        +'<path d="M-300 720L0 700Q300 655 620 660H2000V900H-300Z" fill="#8aa35e"/><rect x="-300" y="765" width="2300" height="85" fill="#e6dac0"/><rect x="-300" y="765" width="2300" height="8" fill="#c9bb9c"/><rect x="-300" y="850" width="2300" height="350" fill="#54606b"/>'
        +palm(712,690,400,1.15)+palm(1480,700,480,1.3)
        +'<rect x="800" y="672" width="520" height="20" fill="#c9bb9c"/>'+studs+rafters
        +'<rect x="806" y="424" width="508" height="16" fill="#b97a35"/><rect x="870" y="296" width="404" height="14" fill="#b97a35"/><rect x="806" y="550" width="508" height="12" fill="#b97a35"/>'
        +'<path d="M820 672L936 440h16L836 672Z" fill="#b97a35"/>'
        +'<rect x="1110" y="440" width="196" height="232" fill="#f3e2c0"/><rect x="1150" y="490" width="110" height="90" fill="#fff8e8"/><rect x="1159" y="499" width="92" height="72" fill="#2b4c7e"/><path d="M1159 571L1214 499h37v14L1190 571Z" fill="#4a72a8"/>'
        +'<path d="M1335 690l55 -235h12l-55 235zM1391 690l55 -235h12l-55 235z" fill="#c2541f"/>'+''.join(f'<rect x="{1348+k*13}" y="{640-k*55}" width="62" height="9" fill="#c2541f"/>' for k in range(4)))
SCENES = {'house': scene_house, 'condo': scene_condo, 'street': scene_street, 'coast': scene_coast, 'billboard': scene_billboard}
def scene(d):
    return SCENES[d['scene']](*d.get('sceneText', []))

svg=lambda inner,vb='0 0 1600 900',st='':f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="{vb}" preserveAspectRatio="xMidYMid slice" style="display:block;{st}">{inner}</svg>'

def front_page(d):
    crop='690 170 760 600'
    return f'''<style>body{{background:radial-gradient(circle at 35% 30%,#2f6494,#1f4e79 55%,#153a5c)}}
.p{{position:absolute;left:215px;top:122px;width:1130px;height:1000px;background:#f6f0e2;transform:rotate(-3.5deg);box-shadow:0 3px 0 #ddd3bd,0 8px 0 #efe7d5,0 11px 0 #cfc4ab,0 40px 70px rgba(5,20,38,.55);padding:34px 48px;color:#1d1b18}}
.m{{font:700 104px/1 Black;text-align:center;letter-spacing:1px}} .r{{display:flex;justify-content:space-between;border-top:3px solid;border-bottom:3px solid;margin:14px 0 20px;padding:7px 4px;font:700 22px SSerif}}
h1{{font:900 {d.get('headlineSize', 72)}px/1 SSerif;letter-spacing:-1.5px;margin:0 0 22px;text-align:center;white-space:nowrap}}
.g{{display:grid;grid-template-columns:236px 1fr 236px;gap:26px}} .c{{font:400 17.5px/1.36 SSerif;hyphens:auto;height:560px;overflow:hidden}}
.pic{{position:relative;height:440px;overflow:hidden;border:2px solid #1d1b18}} .pic svg{{width:100%;height:100%;filter:grayscale(1) contrast(1.25) sepia(.18)}}
.pic:after{{content:"";position:absolute;inset:0;background:radial-gradient(circle,#1d1b18 0 24%,transparent 30%) 0 0/5px 5px;opacity:.2}}
.fold{{position:absolute;left:0;right:0;top:520px;height:70px;background:linear-gradient(transparent,rgba(90,70,40,.13) 48%,rgba(255,255,255,.18) 52%,transparent)}}</style>
<div class="p"><div class="m">Real Estate News</div><div class="r"><span>{d['scope']}</span><span>For Sale By Owner</span><span>{d['date']}</span></div><h1>{d['headline']}</h1>
<div class="g"><div class="c" lang="en">{d['body']*2}</div><div class="pic">{svg(scene(d),crop)}</div><div class="c" lang="en">{d['body'][len(d['body'])//2:].split('. ',1)[1]+d['body']*2}</div></div><div class="fold"></div></div>
<svg viewBox="0 0 1600 900" style="position:absolute;inset:0"><defs><filter id="s" x="-30%" y="-30%" width="170%" height="170%"><feDropShadow dx="10" dy="18" stdDeviation="14" flood-color="#04121f" flood-opacity=".5"/></filter><radialGradient id="k"><stop offset="0" stop-color="#6b3f22"/><stop offset=".8" stop-color="#452512"/><stop offset="1" stop-color="#2e170a"/></radialGradient></defs>
<g filter="url(#s)" transform="translate(0 -65)"><path d="M1520 610q95 -10 95 62t-100 58" fill="none" stroke="#e9e3d6" stroke-width="30"/><circle cx="1420" cy="670" r="150" fill="#faf6ec"/><circle cx="1420" cy="670" r="132" fill="#e4dccb"/><circle cx="1420" cy="674" r="122" fill="url(#k)"/><path d="M1335 610a105 105 0 0 1 90 -38" stroke="#a87650" stroke-width="9" fill="none" stroke-linecap="round" opacity=".7"/></g>
<g filter="url(#s)" transform="translate(118 530) rotate(8) scale(.92)"><circle cx="0" cy="0" r="46" fill="none" stroke="#c9ced4" stroke-width="9"/>
<g transform="rotate(35) translate(0 40)"><circle cy="38" r="36" fill="#d9a441"/><circle cy="26" r="11" fill="#1f4e79"/><path d="M-10 68h20v112l-10 12l-10 -12z" fill="#d9a441"/><path d="M10 110h16v12h-10v10h14v12h-14v10h10v12h-16z" fill="#d9a441"/></g>
<g transform="rotate(-38) translate(0 40)"><path d="M-52 40L0 -6L52 40V104H-52Z" fill="#c2541f"/><circle cy="18" r="8" fill="#1f4e79"/><rect x="-13" y="62" width="26" height="42" fill="#f6f0e2"/></g></g></svg>'''

def news_desk(d):
    # Oswald capitals run about 0.5em wide; the column is 540px.
    size = min(168, int(540 / (.5 * max(map(len, d['headlineLines'])))), 290 // len(d['headlineLines']))
    # Center the headline between the tag (ends at 218) and the strip (starts at 596).
    top = 407 - int(size * 1.12 * len(d['headlineLines']) / 2)
    icon='690 235 780 538' if d['scene'] != 'condo' else '640 190 880 590'
    return f'''<style>body{{background:#10304f}}
.bg svg{{position:absolute;inset:0;width:1600px;height:900px}}
.tag{{position:absolute;left:200px;top:142px;display:flex;font:600 44px/76px Oswald;letter-spacing:3px;color:#fff}}.tag b{{background:#c2541f;padding:0 28px;font-weight:600}}.tag span{{background:#fff;color:#1f4e79;padding:0 28px}}
.pic{{position:absolute;right:200px;top:142px;width:600px;height:420px;border:10px solid #fff;overflow:hidden;box-shadow:0 24px 60px rgba(0,0,0,.45)}}.pic svg{{width:100%;height:100%}}
.big{{position:absolute;left:196px;top:{top}px;width:600px;font:600 {size}px/1.12 Oswald;color:#fff;letter-spacing:-1px;white-space:nowrap}}
.l{{position:absolute;left:0;top:596px;width:1600px;height:100px;background:#fff;display:flex;align-items:center;padding-left:200px;font:600 60px Oswald;color:#1f3a5f}}.l:before{{content:"";position:absolute;left:0;top:0;width:44px;height:100px;background:#c2541f}}
.t{{position:absolute;left:0;top:696px;width:1600px;height:204px;background:#1f4e79;color:#fff;font:400 36px/82px Oswald;padding-left:200px;letter-spacing:2px;white-space:nowrap}}.t i{{font-style:normal;color:#f2a65a;padding:0 24px}}</style>
<div class="bg">{svg('<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#2b679c"/><stop offset="1" stop-color="#0d2741"/></linearGradient></defs><rect width="1600" height="900" fill="url(#g)"/><g fill="none" stroke="#fff" opacity=".10" stroke-width="3"><circle cx="330" cy="420" r="430"/><ellipse cx="330" cy="420" rx="250" ry="430"/><ellipse cx="330" cy="420" rx="85" ry="430"/><path d="M-100 420H760M-60 230H720M-60 610H720M60 80H600"/></g><path d="M900 0H1130L830 900H600Z" fill="#fff" opacity=".05"/>')}</div>
<div class="tag"><b>NEWS</b><span>{d['scope'].upper()}</span></div><div class="big">{'<br>'.join(d['headlineLines'])}</div>
<div class="pic">{svg(scene(d),icon)}</div><div class="l">{d['strip']}</div><div class="t">REAL ESTATE NEWS<i>&#9632;</i>FOR SALE BY OWNER<i>&#9632;</i>{d['date'].upper()}</div>'''

# Which part of the scene the little paper in the rack shows.
MINI = {'house': '700 345 740 295', 'condo': '740 420 680 271', 'billboard': '690 195 830 331'}


def news_rack(d):
    L=d['headlineLines']
    mini=f'<svg x="222" y="452" width="296" height="118" viewBox="{MINI.get(d["scene"], "700 330 740 330")}" preserveAspectRatio="xMidYMin slice">{scene(d)}</svg>'
    rack=f'''<ellipse cx="380" cy="842" rx="290" ry="20" fill="#000" opacity=".22"/>
<path d="M215 770h34v70h-34zM511 770h34v70h-34z" fill="#163a5c"/><path d="M195 832h75v14h-75zM490 832h75v14h-75z" fill="#163a5c"/>
<path d="M590 150l34 26v560l-34 40z" fill="#163a5c"/>
<rect x="150" y="128" width="440" height="648" rx="14" fill="#1f4e79"/><rect x="150" y="128" width="440" height="22" rx="11" fill="#3d76a8"/>
<rect x="172" y="160" width="396" height="118" fill="#c2541f"/><text x="370" y="257" text-anchor="middle" font-family="Oswald" font-weight="600" font-size="104" letter-spacing="14" fill="#fff8e8">NEWS</text>
<rect x="180" y="296" width="380" height="330" rx="8" fill="#0f2b45"/><rect x="200" y="314" width="340" height="312" fill="#f9f2e0"/>
<text x="370" y="350" text-anchor="middle" font-family="Black" font-weight="700" font-size="33" fill="#1d1b18">Real Estate News</text><path d="M216 360H524" stroke="#1d1b18" stroke-width="3"/>
<text x="370" y="403" text-anchor="middle" font-family="Oswald" font-weight="600" font-size="44" fill="#1d1b18" textLength="296" lengthAdjust="spacingAndGlyphs">{L[0]}</text><text x="370" y="441" text-anchor="middle" font-family="Oswald" font-weight="600" font-size="34" fill="#1d1b18" textLength="296" lengthAdjust="spacingAndGlyphs">{L[1]}</text>{mini}
<g fill="#b9ad95">{''.join(f'<rect x="{x}" y="{y}" width="136" height="6"/>' for x in(222,382) for y in(584,598,612))}</g>
<path d="M200 626L390 314H470L280 626Z" fill="#fff" opacity=".13"/><rect x="180" y="296" width="380" height="330" rx="8" fill="none" stroke="#3d76a8" stroke-width="9"/>
<rect x="290" y="650" width="160" height="26" rx="13" fill="#dfe6ea"/><rect x="290" y="667" width="160" height="9" rx="4" fill="#9fb0b8"/><rect x="180" y="700" width="380" height="50" fill="#fff8e8"/><text x="370" y="737" text-anchor="middle" font-family="Oswald" font-weight="600" font-size="31" letter-spacing="3" fill="#1f4e79">{d['scope'].upper()}</text>'''
    return '<style>body>svg{width:1600px;height:900px}</style>'+svg(scene(d)+rack, '-75 -28 1840 1035')
LOOKS = {'front-page': front_page, 'news-desk': news_desk, 'news-rack': news_rack}


def main():
    out = f'{HERE}/build'
    os.makedirs(out, exist_ok=True)
    fonts = ''.join(font(*f) for f in FONTS)
    only = sys.argv[1:]
    for story in json.load(open(f'{HERE}/stories.json')):
        if only and story['slug'] not in only:
            continue
        html = f'<!doctype html><meta charset="utf-8"><style>{fonts}{CSS}</style>{LOOKS[story["look"]](story)}'
        with open(f'{out}/{story["slug"]}.html', 'w') as f:
            f.write(html)
        print(story['slug'])


if __name__ == '__main__':
    main()
