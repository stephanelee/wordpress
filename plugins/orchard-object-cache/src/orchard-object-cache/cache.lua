-- Each group keeps its format until it is flushed. An untagged generation
-- belongs to the original per-object layout; Redis 7.4+ can create hash groups.
local root, op, scope = KEYS[1], ARGV[1], ARGV[2]
if op == 'flush' then return {redis.call('UNLINK', root)} end

-- Scan one page per call. The directory check and removals are atomic with
-- respect to other workers creating groups or converting their storage layout.
if op == 'sweep' then
    local pattern = root .. ':' .. (scope == '' and '*' or scope .. ':*')
    local page = redis.call('SCAN', ARGV[4], 'MATCH', pattern, 'COUNT', 128)
    if #page[2] > 0 then
        local directory = redis.call('HGETALL', root)
        local active = {}
        for i = 2, #directory, 2 do active[directory[i]] = true end
        for i = 1, #page[2] do
            local key = page[2][i]
            local suffix = string.sub(key, #root + 2)
            local id = string.match(suffix, '^([0-9a-f]+):') or string.match(suffix, '^sample:([0-9a-f]+)$')
            local hash = string.match(suffix, '^[!~]([0-9a-f]+)$')
            if hash then id = hash end
            if id and #id == 32 and (scope == '' or id == scope) and not active[hash and suffix or id] then
                redis.call('UNLINK', key)
            end
        end
    end
    return {page[1]}
end

if op == 'memory_page' then
    local cursor = ARGV[4]
    local bytes = 0
    if cursor == '0' then bytes = redis.call('MEMORY', 'USAGE', root) or 0 end
    local page = redis.call('SCAN', cursor, 'MATCH', root .. ':*', 'COUNT', 128)
    for _, key in ipairs(page[2]) do
        local size = redis.call('MEMORY', 'USAGE', key)
        bytes = bytes + (size or 0)
    end
    return {page[1], bytes}
end

if op == 'history' then
    local rows = {}
    for i = 4, #ARGV do rows[#rows+1] = redis.call('HGETALL', root .. ':hour:' .. ARGV[i]) end
    return rows
end

if op == 'record' or op == 'stats' then
    local bucket = root .. ':hour:' .. scope
    if op == 'stats' then return redis.call('HGETALL', bucket) end
    for i = 4, #ARGV, 2 do
        redis.call('HINCRBY', bucket, ARGV[i], ARGV[i+1])
    end
    redis.call('EXPIRE', bucket, 90000)
    return {1}
end

-- A byte at the first disallowed offset means the value cannot fit. The probe and
-- GET are atomic inside this script and use the same commands as existing installs.
local function bounded_string(key, budget)
    if redis.call('GETRANGE', key, budget, budget) == '' then
        local value = redis.call('GET', key)
        if value and value ~= '' then return value end
    end
end

-- All groups in a public route share one round trip and one byte budget.
if op == 'route_prime' then
    local reply, budget = {}, math.min(65536, tonumber(ARGV[4]))
    local i, remaining = 5, 64
    while i <= #ARGV and remaining > 0 and budget > 0 do
        local name, count = ARGV[i], tonumber(ARGV[i+1])
        local gen = redis.call('HGET', root, name)
        i = i + 2
        if gen then
            local group = root .. ':' .. gen
            local tag = string.sub(gen, 1, 1)
            for j = i, i + math.min(count, remaining) - 1 do
                local key = ARGV[j]
                local available = budget - #key - #name
                local value
                if available > 0 then
                    if tag == '~' or tag == '!' then
                        local size = redis.call('HSTRLEN', group, key)
                        if size > 0 and size <= available then value = redis.call('HGET', group, key) end
                    else
                        value = bounded_string(group .. ':' .. key, available)
                    end
                    if value and #value > 0 and #value <= available then
                        reply[#reply+1], reply[#reply+2], reply[#reply+3] = name, key, value
                        budget = available - #value
                    end
                end
            end
        end
        i, remaining = i + count, remaining - count
    end
    return reply
end

local generation = redis.call('HGET', root, scope)
local layout = generation and string.sub(generation, 1, 1)
local hash = layout == '~' or layout == '!'
if op == 'flush_group' then
    redis.call('HDEL', root, scope)
    if hash then redis.call('UNLINK', root .. ':' .. generation) end
    if generation and not hash then redis.call('UNLINK', root .. ':sample:' .. generation) end
    return {generation and not hash and generation or false}
end
if not generation then
    local modern = (redis.REDIS_VERSION_NUM or 0) >= 0x070400
    local batch = op == 'set' and #ARGV >= 8 and #ARGV <= 260
    hash = batch or (modern and #ARGV <= 260)
    layout = hash and (modern and '~' or '!') or ''
    generation = ''
    if op == 'set' or op == 'add' then
        generation = layout .. ARGV[3]
        redis.call('HSET', root, scope, generation)
    end
end

-- Reads and unconditional writes return a directory hint as their final item.
-- Clients revalidate it on Redis before consuming any native HMGET result.
local function tagged(reply)
    reply[#reply+1] = generation ~= '' and generation or false
    return reply
end

if hash then
    local group = root .. ':' .. generation
    -- After two cold single reads, optionally bring a small group's other fields
    -- across the wire. HSTRLEN bounds the response even when one field is huge.
    if op == 'prime' then
        local field = ARGV[4]
        local value = redis.call('HGET', group, field)
        local reply = {value}
        if value and redis.call('HLEN', group) <= 128 then
            local budget = math.min(32768, tonumber(ARGV[5]))
            local names = redis.call('HKEYS', group)
            for i = 1, #names do
                local name = names[i]
                local bytes = #name + redis.call('HSTRLEN', group, name)
                if name ~= field and name ~= ARGV[6] and bytes <= budget then
                    reply[#reply+1] = name
                    reply[#reply+1] = redis.call('HGET', group, name)
                    budget = budget - bytes
                end
            end
        end
        return tagged(reply)
    end
    if op == 'get' then return tagged(redis.call('HMGET', group, unpack(ARGV, 4))) end
    if op == 'cas' then
        local field, expected, value = ARGV[4], ARGV[5], ARGV[6]
        if redis.call('HGET', group, field) ~= expected then return {0} end
        if layout == '!' then
            redis.call('HSET', group, field, value)
            return {1}
        end
        local expiry = redis.call('HPEXPIRETIME', group, 'FIELDS', 1, field)[1]
        redis.call('HSET', group, field, value)
        if expiry >= 0 then redis.call('HPEXPIREAT', group, expiry, 'FIELDS', 1, field) end
        return {1}
    end
    local result = {}
    if op == 'delete' then
        for i = 4, #ARGV do result[#result+1] = redis.call('HDEL', group, ARGV[i]) end
        return result
    end
    local ttl = ARGV[4]
    local count = op == 'set' and #ARGV == 6 and redis.call('HLEN', group) or 0
    if layout == '!' or (count > 128 and count <= 384) then
        local remaining = redis.call('PTTL', group)
        if remaining == -2 and op == 'set' and #ARGV >= 8 and #ARGV <= 260 then
            redis.call('HSET', group, unpack(ARGV, 5))
            redis.call('EXPIRE', group, ttl)
            return tagged({})
        end
        -- Convert bounded hashes when a group grows or needs independent TTLs.
        -- Preserve both key-level and field-level deadlines during the switch.
        local names = redis.call('HKEYS', group)
        local deadlines = layout == '~' and redis.call('HPTTL', group, 'FIELDS', #names, unpack(names))
        generation = string.sub(generation, 2)
        local prefix = root .. ':' .. generation .. ':'
        local sample = {}
        for i = 1, #names do
            local name = names[i]
            local lifetime = deadlines and deadlines[i] >= 0 and deadlines[i] or remaining
            local value = redis.call('HGET', group, name)
            if value then
                redis.call('SET', prefix .. name, value, 'PX', math.max(1, lifetime))
                if #sample < 256 and #name <= 128 then sample[#sample+1] = name end
            end
        end
        redis.call('SET', root .. ':sample:' .. generation, cmsgpack.pack(sample), 'EX', 604800)
        redis.call('HSET', root, scope, generation)
        redis.call('UNLINK', group)
    else
        local fields = {}
        local deadline = redis.call('PEXPIRETIME', group)
        if deadline == -2 and op == 'set' and #ARGV >= 8 then
            redis.call('HSET', group, unpack(ARGV, 5))
            redis.call('EXPIRE', group, ttl)
            return tagged({})
        end
        if deadline >= 0 then
            local old = redis.call('HKEYS', group)
            redis.call('HPEXPIREAT', group, deadline, 'FIELDS', #old, unpack(old))
            redis.call('PERSIST', group)
        end
        if op == 'set' then
            redis.call('HSET', group, unpack(ARGV, 5))
            for i = 5, #ARGV, 2 do fields[#fields+1] = ARGV[i] end
        else
            for i = 5, #ARGV, 2 do
                local field, value = ARGV[i], ARGV[i+1]
                local exists = redis.call('HEXISTS', group, field) == 1
                if (op == 'replace') == exists then
                    redis.call('HSET', group, field, value)
                    fields[#fields+1] = field
                    result[#result+1] = 1
                else
                    result[#result+1] = 0
                end
            end
        end
        if #fields > 0 then redis.call('HEXPIRE', group, ttl, 'FIELDS', #fields, unpack(fields)) end
        -- Every unconditional HSET succeeded; avoid sending one integer per field.
        return op == 'set' and tagged({}) or result
    end
end

local prefix = root .. ':' .. generation .. ':'
local result = {}
if op == 'get' or op == 'prime' then
    if op == 'prime' then
        local field, budget = ARGV[4], tonumber(ARGV[5])
        local reply = {redis.call('GET', prefix .. field)}
        local packed = reply[1] and redis.call('GET', root .. ':sample:' .. generation)
        if packed then
            local sample = cmsgpack.unpack(packed)
            for i = 1, #sample do
                local name = sample[i]
                if name ~= field and name ~= ARGV[6] and #name < budget then
                    local value = bounded_string(prefix .. name, budget - #name)
                    if value then
                        reply[#reply+1], reply[#reply+2] = name, value
                        budget = budget - #name - #value
                    end
                end
            end
        end
        return tagged(reply)
    end
    if #ARGV == 4 then return tagged({redis.call('GET', prefix .. ARGV[4])}) end
    local keys = {}
    for i = 4, #ARGV do keys[#keys+1] = prefix .. ARGV[i] end
    return tagged(redis.call('MGET', unpack(keys)))
end
if op == 'cas' then
    local key = prefix .. ARGV[4]
    if redis.call('GET', key) ~= ARGV[5] then return {0} end
    redis.call('SET', key, ARGV[6], 'KEEPTTL')
    return {1}
end
if op == 'delete' then
    for i = 4, #ARGV do result[#result+1] = redis.call('UNLINK', prefix .. ARGV[i]) end
    return result
end
local ttl = ARGV[4]
for i = 5, #ARGV, 2 do
    local args = {prefix .. ARGV[i], ARGV[i+1], 'EX', ttl}
    if op == 'add' then args[5] = 'NX' end
    if op == 'replace' then args[5] = 'XX' end
    result[#result+1] = redis.call('SET', unpack(args)) and 1 or 0
end
-- A bounded directory of names helps a fresh worker batch its next cold reads.
-- Values and deadlines always come from the authoritative per-object keys.
if op == 'set' and #ARGV >= 8 then
    local sample = {}
    for i = 5, math.min(#ARGV, 515), 2 do
        if #ARGV[i] <= 128 then sample[#sample+1] = ARGV[i] end
    end
    redis.call('SET', root .. ':sample:' .. generation, cmsgpack.pack(sample), 'EX', ttl)
elseif op == 'add' or (op == 'set' and scope == 'g:translation_files') then
    -- WordPress often populates groups with add/add_multiple. Remember only
    -- names that were actually inserted. Failed adds need no metadata I/O.
    local sample, sample_key
    for i = 1, #result do
        local name = ARGV[3 + i * 2]
        if result[i] == 1 and #name <= 128 and #ARGV[4 + i * 2] <= 8192 then
            if not sample then
                sample_key = root .. ':sample:' .. generation
                local packed = redis.call('GET', sample_key)
                sample = packed and cmsgpack.unpack(packed) or {}
                if #sample >= 32 then sample = nil; break end
            end
            local known = false
            for j = 1, #sample do
                if sample[j] == name then known = true; break end
            end
            if not known then sample[#sample+1] = name end
            if #sample == 32 then break end
        end
    end
    if sample then
        redis.call('SET', sample_key, cmsgpack.pack(sample), 'EX', ttl)
    end
end
return op == 'set' and tagged({}) or result
