#!/usr/bin/env python3
"""Report long source-comment blocks for manual cleanup."""
import re
import subprocess
from pathlib import Path

EXTS={".php",".js",".jsx",".ts",".tsx",".vue",".css",".scss",".sql",".sh",".py",".go",".java",".kt",".swift",".rb"}
START=re.compile(r"^\s*(?://|#|--|/\*|\*|<!--)")
TAG=re.compile(r"@(?:param|return|throws|template|var|property|deprecated|see|since|inheritdoc|phpstan|psalm)\b",re.I)

def main():
    files=subprocess.run(["git","ls-files","-z"],check=True,capture_output=True).stdout.split(b"\0")
    findings=[]
    for raw in files:
        if not raw: continue
        path=Path(raw.decode())
        if path.suffix.lower() not in EXTS: continue
        try: lines=path.read_text(encoding="utf-8").splitlines()
        except (OSError,UnicodeError): continue
        block=[]; start=0; inside=False
        for n,line in enumerate(lines,1):
            if START.match(line) or inside:
                if not block: start=n
                block.append(line.strip())
                if "/*" in line and "*/" not in line: inside=True
                if "*/" in line or "-->" in line: inside=False
            else:
                if len(block)>3 and not TAG.search(" ".join(block)) and "Copyright" not in " ".join(block):
                    findings.append((str(path),start,n-1," ".join(block)[:180]))
                block=[]
                inside=False
        if len(block)>3 and not TAG.search(" ".join(block)) and "Copyright" not in " ".join(block):
            findings.append((str(path),start,len(lines)," ".join(block)[:180]))
    report=["# Source comment inventory",f"Long comment blocks over three lines: {len(findings)}",""]
    report += [f"- {p}:{a}-{b}: {sample}" for p,a,b,sample in findings]
    text="\n".join(report)+"\n"
    Path("comment-inventory.md").write_text(text,encoding="utf-8")
    print(text)
if __name__=="__main__": main()
