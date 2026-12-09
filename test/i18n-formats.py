#!/usr/bin/env python3
# Message formats of Costrel, for test/run.sh (Shive's test/i18n-formats.py, adapted): every text
# that reaches a person in a message and therefore needs German - prints "<file>:<line>\t<format>",
# $VAR / ${..} / $(..) / $((..)) / jq's \(..) / PHP's {$..} and $var turned into %s.
#   shell  die "..", cd_refuse "..", cd_notify <level> "<subject>" "<description>" (the description
#          split at <br>, one message per line), log ".." on a line that exits with an error (the
#          GUI shows a script's last line), and the strings of a jq program whose output is
#          assigned to a variable (`x=$(jq -r '... "..\(.n).." ...'`: the parts of notifications).
#          die and log lose the script's prefix ("setup: ", "$CD_WHAT: ") like api.php does.
#          Strings inside a jq \(..) are not seen: the suite's corpus covers them.
#   PHP    validation errors, API failures, thrown errors and the message fields of replies
#          ($err[] = .., return [null, ..] and [null, [..]], fail(..) and fail($x ?: ..), throw new X(..), 'error' => .., 'hint' => ..,
#          'why' => .., 'reason' => .., 'subject' => .., 'text' => .., $r['why'] = .., the problems of
#          the array check) and both branches of a ?: that chooses between texts (one for 1, one for
#          more); not on lines that log, not in comments
# A format counts when it has two words of 2+ letters (placeholders not counted) and 6 letters in
# all - single words are data or t() keys. Perl helpers (costrel-inotify) only write to logs.
import re, sys

def dq_string(s, i):
    """s[i] == '"': (content, end) of a bash double-quoted string; expansions become \\x00"""
    j = i + 1; out = ''
    while j < len(s):
        c = s[j]
        if c == '\\': out += s[j:j + 2]; j += 2; continue
        if c == '"': return out, j + 1
        if s.startswith('$((', j):
            out += '\x00'; j = s.index('))', j) + 2; continue
        if s.startswith('$(', j):
            d = 0; k = j + 1; q = None
            while k < len(s):
                ch = s[k]
                if q:
                    if ch == '\\': k += 2; continue
                    if ch == q: q = None
                elif ch in '"\'': q = ch
                elif ch == '(': d += 1
                elif ch == ')':
                    d -= 1
                    if d == 0: break
                k += 1
            out += '\x00'; j = k + 1; continue
        if s.startswith('${', j):            # ${x:+<br>$x}: an optional line of its own
            k = s.index('}', j) + 1
            out += ('<br>\x00<br>' if '<br>' in s[j:k] else '\x00'); j = k; continue
        m = re.match(r'\$([A-Za-z_][A-Za-z0-9_]*|[0-9#?$!@*])', s[j:])
        if m: out += '\x00'; j += len(m.group(0)); continue
        out += c; j += 1
    return out, j

def jq_strings(prog):
    """the string literals of a jq program; \\( .. ) (nested, with strings inside) becomes \\x00"""
    res = []; i = 0
    while i < len(prog):
        if prog[i] != '"': i += 1; continue
        j = i + 1; out = ''
        while j < len(prog) and prog[j] != '"':
            if prog.startswith('\\(', j):
                d = 1; k = j + 2; q = False
                while k < len(prog) and d:
                    ch = prog[k]
                    if q:
                        if ch == '\\': k += 1
                        elif ch == '"': q = False
                    elif ch == '"': q = True
                    elif ch == '(': d += 1
                    elif ch == ')': d -= 1
                    k += 1
                out += '\x00'; j = k; continue
            if prog[j] == '\\': out += prog[j + 1:j + 2]; j += 2; continue
            out += prog[j]; j += 1
        res.append(out); i = j + 1
    return res

def fmt(x):
    x = x.replace('\\"', '"').replace('\\$', '$').replace('\\`', '`')
    return re.sub('\x00+', '%s', x)

def wordy(f):
    w = re.findall(r'[A-Za-z]{2,}', re.sub(r'%[sd]', ' ', f))
    return len(w) >= 2 and sum(map(len, w)) >= 6

res = {}
def add(F, where):
    for part in F.split('<br>'):
        part = part.strip()
        if wordy(part): res.setdefault(part, where)

shell_call = re.compile(r'\b(die|cd_refuse|cd_notify (?:normal|warning|alert|"\$[^"]*")|log)\s+(?=")')
PREFIX = re.compile(r'^(?:%s|run|verify|restore|setup|assign|share|inventory|plan|watch|auto|trigger): ')   # i18n.php COSTREL_SCRIPT_PREFIX
jq_assign = re.compile(r"\b[A-Za-z_][A-Za-z0-9_]*=\"?\$\(jq\b[^']*'")

def php_fmt(x):
    x = x.replace("\\'", "'").replace('\\"', '"')
    return re.sub(r'\{\$[^}]*\}|\$[A-Za-z_][A-Za-z0-9_]*(?:\[[^\]]*\])*(?:->\w+)?', '%s', x)

MSGKEY = r"'(?:error|hint|why|mode_why|reason|subject|text|msg)'"
php_q = (r"(?:\$errs?\[\]\s*=|\$e\[\]\s*=|\$errors\[\]\s*=|\$warn(?:ings)?\[\]\s*=|\$bad\s*=|"
         r"return\s*\[\s*null\s*,\s*\[?|return\s*\[\s*false\s*,|fail\((?:\$\w+\s*\?:\s*)?|throw new \w+\(|"
         r"\$\w+(?:\[[^\]]*\])*\[" + MSGKEY + r"\]\s*=(?!=)|" + MSGKEY + r"\s*=>|"
         r"\$add\('\w+',\s*[^,]+,)\s*")   # the last: a problem of the array check (array.php)

def php_tokens(line):
    """a PHP line as [(kind, text)]: 'str' (the content of a '..' or ".." literal) and 'code';
    a // or # comment ends the line"""
    out = []; i = 0; code = ''
    while i < len(line):
        c = line[i]
        if c in '\'"':
            if code: out.append(('code', code)); code = ''
            j = i + 1
            while j < len(line) and line[j] != c: j += 2 if line[j] == '\\' else 1
            out.append(('str', line[i + 1:j])); i = j + 1; continue
        if line.startswith('//', i) or (c == '#' and not line.startswith('#[', i)): break
        code += c; i += 1
    if code: out.append(('code', code))
    return out

def php_messages(path):
    for n, line in enumerate(open(path, encoding='utf-8'), 1):
        t = line.lstrip()
        if t.startswith(('*', '/*', '//', '#')) or re.search(r'_log\(', line): continue   # comments; log lines stay English
        for rx in (php_q + r"'((?:[^'\\]|\\.)*)'", php_q + r'"((?:[^"\\]|\\.)*)"'):
            for m in re.finditer(rx, line):
                rest = line[m.end():].lstrip()
                if rest.startswith('.'): continue        # continued by concatenation: not a whole message
                yield n, php_fmt(m.group(1))
        # both branches of a ?: that chooses between texts ("1 unit is .." / "%d units are .."):
        # a literal right after a ? or : of the code, not continued by concatenation, with a space in it
        tok = php_tokens(line)
        for k, (kind, text) in enumerate(tok):
            if kind != 'str' or ' ' not in text or k == 0: continue
            before = tok[k - 1][1].rstrip() if tok[k - 1][0] == 'code' else ''
            after = tok[k + 1][1].lstrip() if k + 1 < len(tok) and tok[k + 1][0] == 'code' else ''
            if not before or before.endswith(('??', '::', '?:')) or before[-1] not in '?:' or after.startswith('.'): continue
            if not re.match(r'[\w%{$]', text): continue        # ", 3 could not be read": a piece of a longer line
            yield n, php_fmt(text)

# $CD_FAILED (lib/attach.sh: what did not happen) is a word of the message: each value it is given
failed = set()
for f in sys.argv[1:]:
    if not f.endswith('.php'):
        failed.update(re.findall(r'^CD_FAILED="([^"$]*)"', open(f, encoding='utf-8').read(), re.M))

for f in sys.argv[1:]:
    name = f.split('/')[-1]
    if f.endswith('.php'):
        if name == 'i18n.php': continue                  # the translator itself
        for n, F in php_messages(f):
            if not F.lstrip().startswith(('#', '<', '/')): add(F, f"{name}:{n}")
        continue
    lines = open(f, encoding='utf-8').read().split('\n')
    if lines[0].startswith('#!') and 'perl' in lines[0]: continue
    for n, line0 in enumerate(lines, 1):
      if line0.lstrip().startswith('#'): continue
      for line in ([line0.replace('$CD_FAILED', v) for v in sorted(failed)] if '$CD_FAILED' in line0 else [line0]):
        for m in shell_call.finditer(line):
            i = m.end()
            if m.group(1) == 'log' and not re.search(r'\bexit [1-9]', line[i:]): continue
            raw = line[i:]
            c, i = dq_string(line, i)
            F = fmt(c)
            if m.group(1) in ('die', 'log') and (raw.startswith('"$CD_WHAT: ') or not F.startswith('%s')):
                F = PREFIX.sub('', F)
            add(F, f"{name}:{n}")
            if m.group(1).startswith('cd_notify'):       # the description follows the subject
                rest = line[i:].lstrip()
                if rest.startswith('"'):
                    c2, _ = dq_string(rest, 0)
                    add(fmt(c2), f"{name}:{n}")
                elif rest in ('\\', ''):                 # continued on the next line
                    nxt = lines[n].lstrip() if n < len(lines) else ''
                    if nxt.startswith('"'): add(fmt(dq_string(nxt, 0)[0]), f"{name}:{n + 1}")
        m = jq_assign.search(line)
        if m:
            text = '\n'.join(lines[n - 1:n + 12])[m.start():]
            start = text.index("'") + 1
            end = text.index("'", start)
            for s in jq_strings(text[start:end]): add(fmt(s), f"{name}:{n}")

for F, w in res.items(): print(f"{w}\t{F}")
