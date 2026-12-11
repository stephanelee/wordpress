-- Untagged generations store strings. ! marks a shared-expiry hash and ~
-- a field-expiring hash. Mixed groups retain their original hash and write
-- strings under a fresh ID: +<tagged hash ID>:<string ID>.
local function mixed_ids(token)
    local split = token:find(':', 2, true)
    if split then return token:sub(2, split-1), token:sub(split+1) end
    local id = token:sub(2) -- 1.3.10 used one ID for both stores.
    return '!' .. id, id
end
local root, op, scope = KEYS[1], ARGV[1], ARGV[2]
local writing = op == 'set' or op == 'add' or op == 'replace'
-- Explicit WordPress TTLs carry the envelope's Unix millisecond deadline.
-- Positive seconds are relative retention (including the zero-expiry policy).
local deadline = writing and string.sub(ARGV[4], 1, 1) == '@' and string.sub(ARGV[4], 2)
local version = redis.REDIS_VERSION_NUM or 0
local allow_pexpireat = true
if version < 0x070000 and (deadline or op == 'cas' and tonumber(ARGV[7]) > 0) then
    redis.replicate_commands()
end
if op == 'cas' and tonumber(ARGV[7]) > 0 then
    local now = redis.call('TIME')
    if tonumber(now[1]) + tonumber(now[2]) / 1000000 >= tonumber(ARGV[7]) then return {-1} end
end

local function queue_sweep(entry)
    redis.call('RPUSH', root .. ':pending-sweeps', entry)
    redis.call('EXPIRE', root .. ':pending-sweeps', 86400)
end

-- An unstarted inventory covers every retirement through this script.
-- Once collection starts, later flushes must queue their own work.
local function queue_inventory(job, generation)
    local tail = redis.call('LRANGE', root .. ':pending-sweeps', -1, -1)[1]
    if tail and tail:sub(1, 1) == '|' and not redis.call('HGET', root .. ':sweep-progress', tail) then
        redis.call('EXPIRE', root .. ':pending-sweeps', 86400)
    elseif generation and (not tail or tail:sub(1, 1) == '|') then
        queue_sweep(generation .. '|')
    else
        local scratch = root .. ':cleanup:' .. job
        redis.call('HSET', scratch, 'pending', '1')
        redis.call('EXPIRE', scratch, 86400)
        queue_sweep('|' .. job)
    end
end

if op == 'flush' then
    if ARGV[4] then queue_inventory(ARGV[4]) end
    return {redis.call('UNLINK', root)}
end

-- A full flush first collects physical generation IDs, then protects every ID
-- still in the directory, then removes retired keys. IDs are never reused.
-- This ordering also protects writes from workers running an older script.
if op == 'collect' or op == 'protect' or op == 'sweep' then
    local scratch = root .. ':cleanup:' .. (ARGV[5] or '')
    local progress = root .. ':sweep-progress'
    local entry = ARGV[6]
    if entry then
        if (redis.call('HGET', progress, entry) or '') ~= ARGV[7] then return {'stale'} end
        redis.call('EXPIRE', progress, 86400)
        redis.call('EXPIRE', root .. ':pending-sweeps', 86400)
    end
    if scope == '' and redis.call('EXPIRE', scratch, 86400) == 0 then
        if not entry then return redis.error_reply('Orchard Object Cache flush inventory expired') end
        redis.call('HSET', scratch, 'pending', '1')
        redis.call('EXPIRE', scratch, 86400)
        redis.call('HSET', progress, entry, '0|0')
        return {'restarted'}
    end
    local function advance(cursor)
        if not entry then return end
        if cursor ~= '0' then
            redis.call('HSET', progress, entry, ARGV[8] .. '|' .. cursor)
        elseif ARGV[9] == 'done' then
            redis.call('LREM', root .. ':pending-sweeps', 1, entry)
            redis.call('HDEL', progress, entry)
        else
            redis.call('HSET', progress, entry, ARGV[9] .. '|0')
        end
    end
    if op == 'protect' then
        local page = redis.call('HSCAN', root, ARGV[4], 'COUNT', 128)
        for i = 2, #page[2], 2 do
            local gen = page[2][i]
            local tag = gen:sub(1, 1)
            redis.call('HDEL', scratch, gen)
            if tag == '+' then
                local base, id = mixed_ids(gen)
                redis.call('HDEL', scratch, id, base)
            elseif tag == '~' or tag == '!' then
                -- Old string fragments can share a live hash's ID. That hash
                -- can still convert before the sweep, so remember its owner.
                local id = gen:sub(2)
                if redis.call('HGET', scratch, id) then
                    redis.call('HSET', scratch, id, page[2][i-1])
                end
            end
        end
        advance(page[1])
        return {page[1]}
    end
    local pattern = root .. ':' .. (scope == '' and '*' or scope .. ':*')
    local page = redis.call('SCAN', ARGV[4], 'MATCH', pattern, 'COUNT', 128)
    for _, key in ipairs(page[2]) do
        local suffix = string.sub(key, #root + 2)
        local id = suffix:match('^([0-9a-f]+):') or suffix:match('^sample:([0-9a-f]+)$')
        local hash = suffix:match('^[!~]([0-9a-f]+)$')
        id = id or hash
        if id and #id == 32 then
            local token = hash and suffix or id
            if op == 'collect' then
                redis.call('HSET', scratch, token, '1')
            elseif scope == id then
                redis.call('UNLINK', key)
            elseif scope == '' then
                local owner = redis.call('HGET', scratch, token)
                if owner and owner ~= '1' then
                    local current = redis.call('HGET', root, owner)
                    if current == id or current == '+' .. id then owner = false end
                end
                if owner then redis.call('UNLINK', key) end
            end
        end
    end
    if scope == '' and op == 'sweep' and page[1] == '0' then redis.call('UNLINK', scratch) end
    advance(page[1])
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

-- A byte at offset budget means the value is too large. The probe and GET are atomic here.
local function bounded_string(key, budget)
    if redis.call('GETRANGE', key, budget, budget) == '' then
        local value = redis.call('GET', key)
        if value and value ~= '' then return value end
    end
end

local max_hash_bytes = 262144
local function small_batch()
    local bytes = 0
    for i = 5, #ARGV do bytes = bytes + #ARGV[i] end
    return bytes <= max_hash_bytes
end

local function bounded_field(group, field, budget)
    local size = redis.call('HSTRLEN', group, field)
    if size > 0 and size <= budget then return redis.call('HGET', group, field) end
end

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
                        value = bounded_field(group, key, available)
                    elseif tag == '+' then
                        local base, id = mixed_ids(gen)
                        if gen:find(':', 2, true) then
                            value = bounded_string(root .. ':' .. id .. ':' .. key, available)
                        end
                        value = value or bounded_field(root .. ':' .. base, key, available)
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
local base, base_token, string_id
if layout == '+' then
    base_token, string_id = mixed_ids(generation)
    base = root .. ':' .. base_token
end
if op == 'flush_group' then
    redis.call('HDEL', root, scope)
    if hash then redis.call('UNLINK', root .. ':' .. generation) end
    if base then
        redis.call('UNLINK', base)
        generation = string_id
    end
    if generation and not hash then
        redis.call('UNLINK', root .. ':sample:' .. generation)
        if ARGV[4] then queue_inventory(ARGV[4], generation)
        else queue_sweep(generation .. '|') end
    end
    return {generation and not hash and generation or false}
end
-- The old same-ID overlay can contain both completed writes and abandoned
-- migration fragments. Only its original hash has unambiguous ownership.
if base and not generation:find(':', 2, true) then
    generation, layout, hash = base_token, '!', true
    base, string_id = nil, nil
    redis.call('HSET', root, scope, generation)
end

-- Compare inside the script so a worker cannot remove a concurrent repair.
if op == 'discard' then
    if not generation then return {0} end
    local field, expected = ARGV[4], ARGV[5]
    local key = root .. ':' .. (string_id or generation) .. ':' .. field
    if not hash then
        local current = redis.call('GET', key)
        if current then
            if current == expected then return {redis.call('UNLINK', key)} end
            return {0}
        end
    end
    local group = base or (hash and root .. ':' .. generation)
    if group and redis.call('HGET', group, field) == expected then
        return {redis.call('HDEL', group, field)}
    end
    return {0}
end

local function update_hash_counter(group, tag, field, value)
    local expiry = tag == '~' and redis.call('HPEXPIRETIME', group, 'FIELDS', 1, field)[1]
    redis.call('HSET', group, field, value)
    if expiry and expiry >= 0 then redis.call('HPEXPIREAT', group, expiry, 'FIELDS', 1, field) end
    return {1}
end

if not generation then
    local modern = (redis.REDIS_VERSION_NUM or 0) >= 0x070400
    local batch = op == 'set' and #ARGV >= 8 and #ARGV <= 260
    hash = (batch or (modern and #ARGV <= 260)) and small_batch()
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
    -- After two cold reads, prefetch a small group's other fields. HSTRLEN bounds
    -- the reply even when one field is huge.
    if op == 'prime' then
        local field = ARGV[4]
        local value = redis.call('HGET', group, field)
        local reply = {value}
        -- Bound the names returned by HKEYS even on pre-upgrade hashes.
        -- A restricted ACL can disable this optional speculative read.
        local footprint = value and redis.call('HLEN', group) <= 128 and redis.pcall('MEMORY', 'USAGE', group, 'SAMPLES', 0)
        if type(footprint) == 'number' and footprint <= max_hash_bytes then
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
        return update_hash_counter(group, layout, field, value)
    end
    local result = {}
    if op == 'delete' then
        for i = 4, #ARGV do result[#result+1] = redis.call('HDEL', group, ARGV[i]) end
        return result
    end
    local ttl = ARGV[4]
    local legacy = layout == '!'
    local remaining = redis.call('PTTL', group)
    if legacy and remaining == -2 and op == 'set' and #ARGV >= 8 and #ARGV <= 260 and small_batch() then
        redis.call('HSET', group, unpack(ARGV, 5))
        if not deadline then
            redis.call('EXPIRE', group, ttl)
            return tagged({})
        end
        if type(redis.pcall('PEXPIREAT', group, deadline)) == 'number' then return tagged({}) end
        allow_pexpireat = false
        -- This new hash was empty on entry. Restricted ACLs can use expiring strings.
        redis.call('UNLINK', group)
    end
    -- Keep existing values and deadlines where they are. Transition a modern hash
    -- before it accepts an oversized write or a set/add batch that could push it past 128 fields.
    local full = not legacy and (not small_batch() or ((op == 'set' or op == 'add') and redis.call('HLEN', group) + (#ARGV - 4) / 2 > 128))
    if legacy or remaining >= 0 or full then
        base_token, string_id = generation, ARGV[3]
        base = remaining ~= -2 and group
        generation = base and '+' .. base_token .. ':' .. string_id or string_id
        redis.call('HSET', root, scope, generation)
    else
        local fields = {}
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
        if #fields > 0 then
            redis.call(deadline and 'HPEXPIREAT' or 'HEXPIRE', group, deadline or ttl, 'FIELDS', #fields, unpack(fields))
        end
        -- A full HSET needs no per-field results.
        return op == 'set' and tagged({}) or result
    end
end

local id = string_id or generation
if base and redis.call('PTTL', base) == -2 then
    base = false
    generation = id
    redis.call('HSET', root, scope, generation)
end
local prefix = root .. ':' .. id .. ':'
local result = {}
if op == 'get' or op == 'prime' then
    if op == 'prime' then
        local field, budget = ARGV[4], tonumber(ARGV[5])
        local reply = {redis.call('GET', prefix .. field)}
        if base and not reply[1] then reply[1] = redis.call('HGET', base, field) end
        local packed = reply[1] and redis.call('GET', root .. ':sample:' .. id)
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
    if #ARGV == 4 and not base then return tagged({redis.call('GET', prefix .. ARGV[4])}) end
    local keys = {}
    for i = 4, #ARGV do keys[#keys+1] = prefix .. ARGV[i] end
    local values = redis.call('MGET', unpack(keys))
    if base then
        for i = 1, #keys do
            if not values[i] then values[i] = redis.call('HGET', base, ARGV[i + 3]) end
        end
    end
    return tagged(values)
end
if op == 'cas' then
    local key = prefix .. ARGV[4]
    local current = redis.call('GET', key)
    if not current and base and redis.call('HGET', base, ARGV[4]) == ARGV[5] then
        return update_hash_counter(base, base_token:sub(1,1), ARGV[4], ARGV[6])
    end
    if current ~= ARGV[5] then return {0} end
    redis.call('SET', key, ARGV[6], 'KEEPTTL')
    return {1}
end
if op == 'delete' then
    for i = 4, #ARGV do
        local removed = redis.call('UNLINK', prefix .. ARGV[i])
        if base then removed = math.max(removed, redis.call('HDEL', base, ARGV[i])) end
        result[#result+1] = removed
    end
    return result
end
local function set_string(key, value, ...)
    if not deadline or version >= 0x060200 then
        return redis.call('SET', key, value, deadline and 'PXAT' or 'EX', deadline or ARGV[4], ...)
    end
    -- Earlier Redis Lua runtimes cannot advertise PXAT support. Start the
    -- relative TTL at this key, then install its exact deadline when permitted.
    local now = redis.call('TIME')
    local remaining = tonumber(deadline) - tonumber(now[1]) * 1000 - math.floor(tonumber(now[2]) / 1000)
    local written = redis.call('SET', key, value, 'PX', math.max(1, remaining), ...)
    if written then
        if remaining <= 0 then
            redis.call('UNLINK', key)
        elseif allow_pexpireat then
            allow_pexpireat = type(redis.pcall('PEXPIREAT', key, deadline)) == 'number'
        end
    end
    return written
end
for i = 5, #ARGV, 2 do
    local args = {prefix .. ARGV[i], ARGV[i+1]}
    local in_base = base and redis.call('HSTRLEN', base, ARGV[i]) > 0
    if op == 'add' and in_base then
        result[#result+1] = 0
    else
        if op == 'add' then args[3] = 'NX' end
        if op == 'replace' and not in_base then args[3] = 'XX' end
        local written = set_string(unpack(args))
        if written and in_base then redis.call('HDEL', base, ARGV[i]) end
        result[#result+1] = written and 1 or 0
    end
end
-- A bounded name directory lets a fresh worker batch cold reads. Values and
-- deadlines still come from the per-object keys.
if op == 'set' and #ARGV >= 8 then
    local sample = {}
    for i = 5, math.min(#ARGV, 515), 2 do
        if #ARGV[i] <= 128 then sample[#sample+1] = ARGV[i] end
    end
    redis.call('SET', root .. ':sample:' .. id, cmsgpack.pack(sample), 'EX', 86400)
elseif op == 'add' or (op == 'set' and scope == 'g:translation_files') then
    -- Remember only names an add actually inserted.
    local sample, sample_key
    for i = 1, #result do
        local name = ARGV[3 + i * 2]
        if result[i] == 1 and #name <= 128 and #ARGV[4 + i * 2] <= 8192 then
            if not sample then
                sample_key = root .. ':sample:' .. id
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
        redis.call('SET', sample_key, cmsgpack.pack(sample), 'EX', 86400)
    end
end
return op == 'set' and tagged({}) or result
