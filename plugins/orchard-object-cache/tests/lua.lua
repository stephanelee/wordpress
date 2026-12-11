-- Run from the plugin directory with Lua 5.1.
local script = loadfile("cache.lua") or assert(loadfile("src/orchard-object-cache/cache.lua"))
local source = debug.getinfo(script, "S").source
local eligible = debug.getinfo(script, "L").activelines
local profiled = {[script] = true}
local hits, commands, db, assertions = {}, {}, {}, 0
local function equal(want, got)
    assertions = assertions + 1
    assert(want == got, tostring(want) .. " != " .. tostring(got))
end
local sweepPage, measured_size, deny_absolute_expiry, pending_tail
local clock_us = "0"
local deadlines, fieldDeadlines = {}, {}
local function dispatch(cmd, key, ...)
    local a = {...}
    commands[#commands+1] = {cmd, key, ...}
    if cmd == "SCAN" then
        if sweepPage then return {"0", sweepPage} end
        equal("namespace:*", a[2])
        if key == "0" then return {"42", {"namespace:hour:1"}} end
        return {"0", {"namespace:expired"}}
    end
    if cmd == "TIME" then return {"100",clock_us} end
    if cmd == "MEMORY" and a[2] == "SAMPLES" then return measured_size or 1024 end
    if cmd == "MEMORY" then return ({namespace=123, ["namespace:hour:1"]=44, ["namespace-extra"]=300})[a[1]] or false end
    if cmd == "HGET" then return (db[key] or {})[a[1]] or false end
    if cmd == "HSET" then
        db[key] = db[key] or {}; fieldDeadlines[key] = fieldDeadlines[key] or {}
        for i = 1,#a,2 do db[key][a[i]] = a[i+1]; fieldDeadlines[key][a[i]] = nil end
        return 1
    end
    if cmd == "HDEL" then
        local removed = 0
        for _,field in ipairs(a) do
            if db[key] and db[key][field] then db[key][field] = nil; removed = removed+1 end
        end
        if db[key] and not next(db[key]) then db[key] = nil end
        return removed
    end
    if cmd == "HMGET" then
        local out = {}; for _,field in ipairs(a) do out[#out+1] = (db[key] or {})[field] or false end
        return out
    end
    if cmd == "HEXISTS" then return (db[key] or {})[a[1]] and 1 or 0 end
    if cmd == "HSTRLEN" then return #((db[key] or {})[a[1]] or "") end
    if cmd == "HKEYS" or cmd == "HLEN" then
        local out = {}; for field in pairs(db[key] or {}) do out[#out+1] = field end
        return cmd == "HLEN" and #out or out
    end
    if cmd == "PTTL" then return db[key] and (deadlines[key] or -1) or -2 end
    if cmd == "PEXPIRETIME" then return db[key] and (deadlines[key] or -1) or -2 end
    if cmd == "PERSIST" then deadlines[key] = nil; return 1 end
    if cmd == "HEXPIRE" or cmd == "HPEXPIREAT" then
        for i = 4,#a do fieldDeadlines[key][a[i]] = a[1] end
        return {}
    end
    if cmd == "HPTTL" then
        local out = {}; for i = 3,#a do out[#out+1] = fieldDeadlines[key][a[i]] or -1 end; return out
    end
    if cmd == "HPEXPIRETIME" then return {fieldDeadlines[key][a[3]] or -1} end
    if cmd == "GETRANGE" then return string.sub(db[key] or "",a[1]+1,a[2]+1) end
    if cmd == "STRLEN" then return #(db[key] or "") end
    if cmd == "GET" then return db[key] or false end
    if cmd == "MGET" then
        local out = {db[key] or false}
        for _, k in ipairs(a) do out[#out+1] = db[k] or false end
        return out
    end
    if cmd == "SET" then
        if (a[4] == "NX" and db[key]) or (a[4] == "XX" and not db[key]) then return false end
        db[key] = a[1]; return "OK"
    end
    if cmd == "UNLINK" then local exists = db[key] ~= nil; db[key] = nil; return exists and 1 or 0 end
    if cmd == "PEXPIREAT" then
        if deny_absolute_expiry then return {err="NOPERM"} end
        deadlines[key] = a[1]; return 1
    end
    if cmd == "LREM" then return 1 end
    if cmd == "LRANGE" then return {pending_tail} end
    if cmd == "RPUSH" then return 1 end
    if cmd == "EXPIRE" then if not db[key] then return 0 end; deadlines[key] = a[1]; return 1 end
    if cmd == "HINCRBY" then
        db[key] = db[key] or {}; db[key][a[1]] = (db[key][a[1]] or 0) + a[2]; return db[key][a[1]]
    end
    if cmd == "HGETALL" or cmd == "HSCAN" then
        local out = {}
        for k, v in pairs(db[key] or {}) do out[#out+1] = k; out[#out+1] = v end
        return cmd == "HSCAN" and {"0", out} or out
    end
    error("Unexpected command " .. cmd)
end
redis = {call = dispatch, pcall = dispatch, replicate_commands = function() return true end, error_reply = function(message) return {err=message} end}
cmsgpack = {pack = function(v) return v end, unpack = function(v) return v end}
local seq = 0
local function run(op, ...)
    seq = seq + 1
    KEYS = {"namespace"}
    ARGV = {op, "group", (op == "add" or op == "set" or op == "replace") and tostring(seq) or "", ...}
    if op == "cas" and ARGV[7] == nil then ARGV[7] = "0" end
    return script()
end
debug.sethook(function(_, line)
    local info = debug.getinfo(2, "Sf")
    if info.source == source then
        if not profiled[info.func] then
            for n in pairs(debug.getinfo(info.func, "L").activelines) do eligible[n] = true end
            profiled[info.func] = true
        end
        hits[line] = true
    end
end, "l")
equal(167, run("memory_page","0")[2]); equal("42", run("memory_page","0")[1]); equal(0, run("memory_page","42")[2])
equal(false, run("get","missing")[1]); equal(nil, db.namespace)
local original = run("set",60,"seed","v")[1]
equal(original,run("set",60,"one","v","two","w")[1])
equal("EX",commands[#commands-1][4]); equal(60,commands[#commands-1][5])
equal("EX",commands[#commands][4]); equal(86400,commands[#commands][5])
local neighbors = run("prime","one",64); equal("two",neighbors[2]); equal("w",neighbors[3])
equal(2,#run("prime","one",0))
equal("v",run("get","one")[1])
local read = run("get","two","missing","one")
equal("w",read[1]); equal(false,read[2]); equal("v",read[3])
equal(0,run("add",30,"one","x")[1]); equal(1,run("add",30,"new","x")[1])
equal("EX",commands[#commands][4]); equal(86400,commands[#commands][5])
equal(0,run("replace",30,"absent","x")[1]); equal(1,run("replace",30,"new","y")[1])
equal(0,run("cas","new","x","z")[1]); equal(1,run("cas","new","y","z")[1])
equal("KEEPTTL",commands[#commands][4]); equal("z",run("get","new")[1])
run("delete","two")
local after_delete = run("prime","one",64)
equal(4,#after_delete); equal("new",after_delete[2]); equal("z",after_delete[3])
local deleted = run("delete","new","absent"); equal(1,deleted[1]); equal(0,deleted[2])
run("flush_group"); equal(false,run("get","one")[1])
local function queued_entry()
    for i = #commands,1,-1 do if commands[i][1] == "RPUSH" then return commands[i][3] end end
end
run("set",60,"grouped","v"); local retired_generation = run("flush_group")[1]
equal(retired_generation .. "|",queued_entry())
run("set",60,"a","v")
local first_group = run("flush_group","unused")[1]
equal(first_group .. "|",queued_entry())
pending_tail = queued_entry()
run("set",60,"b","v"); run("flush_group","batch")
equal("|batch",queued_entry())
pending_tail = queued_entry()
run("set",60,"c","v"); run("flush_group","coalesced")
equal("|batch",queued_entry())
db["namespace:sweep-progress"] = {["|batch"]="0|42"}
run("set",60,"d","v")
local late_group = run("flush_group","late")[1]
equal(late_group .. "|",queued_entry())
pending_tail, db["namespace:sweep-progress"] = nil, nil
run("set",60,"one","fresh"); run("flush"); equal(false,run("get","one")[1])
run("record","requests",1); run("record","requests",2)
equal("EXPIRE",commands[#commands][1]); equal(90000,commands[#commands][3])
local stats = run("stats"); equal("requests",stats[1]); equal(3,stats[2])
local cohort = run("set",30,"a","first","b","second")[1]
equal("!",string.sub(cohort,1,1)); equal(1,run("cas","a","first","new")[1])
run("set",90,"c","third"); equal("new",run("get","a")[1]); equal("third",run("get","c")[1])
run("flush_group")
-- Upgrade in place: a group written by the old script keeps its old layout.
redis.REDIS_VERSION_NUM = 0x070402
run("set", 30, "x", "y")
local tag = db.namespace.group
equal("~", string.sub(tag,1,1))
run("flush_group")
redis.REDIS_VERSION_NUM = nil
run("set", 60, "legacy", "v")
redis.REDIS_VERSION_NUM = 0x070402
equal("v",run("get","legacy")[1]); equal(db.namespace.group,run("prime","legacy",1024)[2])
run("flush_group")
local written = run("set",30,"a","first","b","second")
tag = written[1]
equal("~",string.sub(tag,1,1))
local key = "namespace:" .. tag
equal(nil,deadlines[key]); equal(30,fieldDeadlines[key].a)
equal(1,run("cas","a","first","new")[1]); equal(30,fieldDeadlines[key].a)
equal(0,run("cas","b","stale","ignored")[1])
run("set",10,"c","third")
equal(nil,deadlines[key]); equal(30,fieldDeadlines[key].a); equal(10,fieldDeadlines[key].c)
equal(1,run("cas","c","third","three")[1]); equal(10,fieldDeadlines[key].c)
equal(0,run("add",1,"a","fail")[1]); equal(1,run("add",5,"d","four")[1])
equal(0,run("replace",1,"missing","fail")[1]); equal(1,run("replace",8,"b","two")[1])
local read = run("get","b","d","absent"); equal("two",read[1]); equal("four",read[2]); equal(false,read[3])
measured_size = {err="ACL"}; equal(2,#run("prime","a",65536)); measured_size = nil
local extras = run("prime","a",65536); equal("new",extras[1]); equal(8,#extras)
equal(2,#run("prime","a",0))
equal(1,run("delete","a","z")[1]); equal(false,run("get","a")[1])
run("flush_group"); equal(nil,db[key]); equal(false,run("get","b")[1])
run("set",30,"seed","first")
for i=1,128 do run("set",30,tostring(i),"value") end
run("set",60,"next","new")
equal("first",run("get","seed")[1]); equal("new",run("get","next")[1])
equal(false,string.sub(db.namespace.group,1,1)=="~")
equal("first",run("route_prime",32,"group",2,"seed","missing")[3])
run("flush_group")
equal(0,#run("route_prime",64,"group",1,"absent"))
run("set",30,"item","one","other","second")
equal("one",run("route_prime",14,"group",2,"item","other")[3])
equal(1,#run("history","group"))
-- Legacy string groups populated by conditional adds can read ahead too.
run("flush_group")
redis.REDIS_VERSION_NUM = nil
run("add",30,"a","first","b","second","c","third")
local added = run("prime","a",20)
equal("b",added[2]); equal("second",added[3]); equal("c",added[4])
run("add",30,"b","replacement")
equal("second",run("prime","a",20)[3])
run("delete","b"); run("add",30,"b","fresh"); equal(6,#run("prime","a",64))
for i=1,40 do run("add",30,"extra"..i,"v") end
equal(64,#run("prime","a",4096))
-- Skip the object already read on this request and oversized add samples.
local skipped = run("prime","a",20,"b"); equal("c",skipped[2])
run("flush_group")
run("add",60,"a","v","huge",string.rep("x",8200),"b","small")
local compact = run("prime","a",65536); equal(4,#compact); equal("b",compact[2])
-- A formerly small sample member can grow before the next speculative read.
run("delete","huge"); run("add",60,"huge","small")
run("set",60,"huge",string.rep("x",10000))
local before = #commands
run("prime","a",64)
run("route_prime",64,"group",2,"huge","b")
local checks = 0
for i=before+1,#commands do
    local cmd = commands[i]
    if string.sub(cmd[2], -5) == ":huge" then
        equal("GETRANGE",cmd[1]); equal(cmd[3],cmd[4])
        checks = checks + 1
    end
end
equal(2,checks)
-- A shared cohort keeps its untouched fields while each replacement gets its own TTL.
run("flush_group")
local big = string.rep("x", 262145)
local plain = run("set",30,"huge",big,"other","small")[1]
equal(false,plain:match("^!") ~= nil)
run("flush_group")
local cohort = run("set",30,"a","one","b","two","c","three","d","four")[1]
db["namespace:"..cohort].d = big -- Oversized cohort written by a previous version.
local abandoned = "namespace:"..cohort:sub(2)..":"
db[abandoned.."a"], db[abandoned.."removed"] = "obsolete", "deleted"
local mixed = run("set",60,"new","value")[1]
equal(false,run("get","removed")[1])
equal("+",mixed:sub(1,1))
equal("one",run("prime","a",64)[1])
equal("one",run("route_prime",64,"group",1,"a")[3])
equal("value",run("route_prime",64,"group",1,"new")[3])
equal("one",run("get","a","new")[1])
equal(1,run("cas","a","one","updated")[1])
equal(0,run("add",60,"a","wrong")[1])
equal(1,run("replace",60,"a","right")[1])
equal(1,run("delete","b")[1])
equal("right",run("get","a")[1])
equal("three",run("get","c")[1])
equal(1,run("delete","c","d")[1])
equal(mixed:match(":(.+)$"),run("get","a")[2])
run("flush_group")
local old_cohort = run("set",30,"a","one","b","two")[1]
db["namespace:"..old_cohort] = nil
equal(old_cohort,run("set",30,"a","new","b","new")[1])
db["namespace:"..old_cohort].a = big
run("set",30,"c","value")
run("flush_group")
equal(nil,db["namespace:"..old_cohort])
-- Published 1.3.10 overlays have no per-string ownership information.
db.namespace = {group="+1234"}
db["namespace:!1234"] = {keep="good"}
db["namespace:1234:keep"], db["namespace:1234:deleted"] = "stale", "deleted"
equal("good",run("route_prime",64,"group",2,"keep","deleted")[3])
equal("good",run("get","keep")[1]); equal(false,run("get","deleted")[1])
run("flush_group")
-- A large modern group keeps its fields in place.
redis.REDIS_VERSION_NUM = 0x070402
local modern = run("set",60,"a","one")[1]
db["namespace:"..modern].large = big
for i=1,125 do run("set",60,"small"..i,"v") end
local long_name = string.rep("k",300000)
db["namespace:"..modern][long_name] = "keep"
local transition = #commands
local split = run("set",60,"next","v")[1]
equal("+",split:sub(1,1))
equal(modern,split:match("^%+([^:]+):"))
for i=transition+1,#commands do
    local cmd = commands[i]
    assert(cmd[1] ~= "HKEYS" and cmd[1] ~= "HSCAN")
    if cmd[1] == "HSTRLEN" then equal("next",cmd[3]) end
end
equal("keep",run("get",long_name)[1])
local hot = #commands
for i=1,4 do equal(split,run("set",60,"next","v")[1]) end
for i=hot+1,#commands do
    local cmd = commands[i]
    assert(cmd[1] ~= "HLEN" and cmd[1] ~= "HKEYS")
    if cmd[1] == "HSTRLEN" then equal("next",cmd[3]) end
end
-- Existing fields retain their field TTL while the string overlay is active.
equal(1,run("cas","a","one","updated",101)[1])
equal(60,fieldDeadlines["namespace:"..modern].a)
equal(-1,run("cas","next","v","late",100)[1]); equal("v",run("get","next")[1])
equal(0,run("discard","next","wrong")[1]); equal(1,run("discard","next","v")[1])
equal(1,run("discard","a","updated")[1]); equal(0,run("discard","absent","none")[1])
run("flush_group")
equal(0,run("discard","missing","none")[1])
run("set",30,"a","one")
equal(1,run("discard","a","one")[1])
run("flush_group")
-- Modern hashes switch before a batch can push them past 128 fields (128 + 256 and crossing below 128) or exceed 256 KiB.
equal(1,run("add",30,"seed","first")[1])
for i=1,127 do equal(1,run("add",60,"item"..i,"v")[1]) end
local full_base = db.namespace.group
equal("~",full_base:sub(1,1))
equal(128,dispatch("HLEN","namespace:"..full_base))
local batch_256 = {90}
for i=1,256 do batch_256[#batch_256+1] = "m"..i; batch_256[#batch_256+1] = "x" end
local added_256 = run("add",unpack(batch_256))
equal(256,#added_256); equal(1,added_256[1]); equal(1,added_256[256])
equal("+",db.namespace.group:sub(1,1))
equal(128,dispatch("HLEN","namespace:"..full_base))
equal(30,fieldDeadlines["namespace:"..full_base].seed)
equal(60,fieldDeadlines["namespace:"..full_base].item1)
equal(0,run("add",60,"seed","duplicate")[1])
equal("first",run("get","seed")[1])
equal("x",run("get","m256")[1])
run("flush_group")
for i=1,100 do equal(1,run("add",45,"pre"..i,"v")[1]) end
local cross_base = db.namespace.group
equal("~",cross_base:sub(1,1))
local batch_40 = {90}
for i=1,40 do batch_40[#batch_40+1] = "c"..i; batch_40[#batch_40+1] = "y" end
local added_40 = run("add",unpack(batch_40))
equal(40,#added_40); equal(1,added_40[1]); equal(1,added_40[40])
equal("+",db.namespace.group:sub(1,1))
equal(100,dispatch("HLEN","namespace:"..cross_base))
equal(45,fieldDeadlines["namespace:"..cross_base].pre1)
equal("v",run("get","pre1")[1])
equal("y",run("get","c40")[1])
run("flush_group")
run("set",60,"small","one")
equal("~",db.namespace.group:sub(1,1))
local big_split = run("set",60,"huge",big)[1]
equal("+",big_split:sub(1,1))
equal("one",run("get","small")[1])
equal(big,run("get","huge")[1])
run("flush_group")
-- A pre-1.3.11 modern cohort may still use a key-level deadline.
local timed = run("set",30,"a","one")[1]
deadlines["namespace:"..timed] = 30
equal(1,run("replace",60,"a","two")[1]); equal("two",run("get","a")[1])
redis.REDIS_VERSION_NUM = nil
equal(-1,run("cas","a","two","late",99)[1])

run("flush_group")
local old, live, mixed_id, growing = string.rep("a",32), string.rep("b",32), string.rep("c",32), string.rep("d",32)
run("flush","job")
equal("|job",queued_entry())
pending_tail = "|job"
run("flush","coalesced")
equal("|job",queued_entry())
pending_tail = nil
db.namespace = {group=live, hashed="~"..old, mixed="+"..mixed_id, growing="!"..growing}
local new_base, new_overlay = string.rep("e",32),string.rep("f",32)
db.namespace.new_mixed = "+~"..new_base..":"..new_overlay
local keep = {"namespace:~"..new_base,"namespace:"..new_overlay..":new","namespace:~"..old, "namespace:!"..mixed_id, "namespace:"..mixed_id..":new", "namespace:"..growing..":converted", "namespace:"..live..":key", "namespace:hour:1",
              "namespace:sample:"..live, "namespace:abc:key", "namespace:future"}
local remove = {"namespace:"..new_base..":stale","namespace:!"..old, "namespace:"..old..":a:b", "namespace:sample:"..old}
sweepPage = {}
for _, list in ipairs({keep,remove}) do
    for _, key in ipairs(list) do db[key] = "value"; sweepPage[#sweepPage+1] = key end
end
local start_cleanup = #commands
for _, phase in ipairs({"collect","protect","sweep"}) do
    if phase == "sweep" then db.namespace.growing = growing end
    KEYS={"namespace"}; ARGV={phase,"","","0","job"}; equal("0",script()[1])
end
for i=start_cleanup+1,#commands do assert(commands[i][1] ~= "HGETALL") end
for _, key in ipairs(keep) do equal("value",db[key]) end
for _, key in ipairs(remove) do equal(nil,db[key]) end
equal("Orchard Object Cache flush inventory expired",script().err)
ARGV[2] = old; equal("0",script()[1])
sweepPage = {}; equal("0",script()[1])
local progress = "namespace:sweep-progress"
local function queued(phase, cursor, expected, step, next_step)
    KEYS={"namespace"}; ARGV={phase,"","",cursor,"queued","entry",expected,step,next_step}
    return script()[1]
end
db[progress] = {entry="0|0"}
equal("stale",queued("collect","0","1|0","1","2"))
equal("restarted",queued("collect","0","0|0","1","2"))
equal("1",db["namespace:cleanup:queued"].pending); equal("0|0",db[progress].entry)
sweepPage = nil
db["namespace:pending-sweeps"] = true
deadlines["namespace:pending-sweeps"] = nil
equal("42",queued("collect","0","0|0","1","2")); equal("1|42",db[progress].entry)
equal(86400,deadlines["namespace:pending-sweeps"])
equal("0",queued("collect","42","1|42","1","2")); equal("2|0",db[progress].entry)
sweepPage = {}
equal("0",queued("sweep","0","2|0","3","done"))
equal("LREM",commands[#commands-1][1]); equal("namespace:pending-sweeps",commands[#commands-1][2])
equal(nil,db[progress]); equal(nil,db["namespace:cleanup:queued"])
-- Exercise the absolute-deadline paths, including the documented older ACL.
run("flush_group")
redis.REDIS_VERSION_NUM = 0x070402
local fields = run("set","@105250","a","old","b","old")[1]
equal("105250",fieldDeadlines["namespace:"..fields].a)
redis.REDIS_VERSION_NUM = 0x070000
run("flush_group")
local shared = run("set","@105250","a","old","b","old")[1]
equal("105250",deadlines["namespace:"..shared])
run("flush_group")
deny_absolute_expiry = true
local strings = run("set","@105250","a","old","b","old")[1]
equal("PXAT",commands[#commands-1][4]); equal("105250",commands[#commands-1][5])
equal("EX",commands[#commands][4]); equal(86400,commands[#commands][5])
equal(nil,strings:match("^!")); equal("old",run("get","b")[1])
deny_absolute_expiry = false
run("flush_group")
redis.REDIS_VERSION_NUM = nil
local legacy_string = run("set","@105250","a","old")[1]
equal("PX",commands[#commands-1][4]); equal(5250,commands[#commands-1][5])
equal("105250",deadlines["namespace:"..legacy_string..":a"])
equal(1,run("cas","a","old","fresh",100.25)[1])
clock_us = "500000"
equal(-1,run("cas","a","fresh","late",100.25)[1])
clock_us = "0"
equal(1,run("replace","@99999","a","elapsed")[1])
equal(false,run("get","a")[1])
debug.sethook()
-- Lua 5.1 can assign an unreachable loop-back instruction to a bare "end".
local lines = {}
for line in io.lines(source:sub(2)) do lines[#lines+1] = line end
local total, covered = 0, 0
for line in pairs(eligible) do
    if not lines[line]:match("^%s*end%s*$") then
        total = total + 1
        if hits[line] then covered = covered + 1 else print("Uncovered Lua line " .. line) end
    end
end
print(string.format("%d Lua assertions. Lua executable line coverage: %d/%d", assertions, covered, total))
assert(total == covered)
