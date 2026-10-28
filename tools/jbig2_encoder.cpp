// Test-only bridge to the independently maintained Apache-2.0 jbig2enc MQ encoder.
// Build with -I <jbig2enc/src>, pinned by generate_jbig2.py. Never linked to PHP.
#include "jbig2arith.cc"
#include <iostream>
#include <map>
#include <string>
int main() {
    jbig2enc_ctx coder;
    jbig2enc_init(&coder);
    std::map<std::string, std::vector<uint8_t>> contexts;
    std::string command;
    while (std::cin >> command) {
        if (command == "bit") {
            std::string group; unsigned label, value;
            std::cin >> group >> label >> value;
            if (label >= 65536 || value > 1) return 2;
            auto &buffer = contexts[group];
            if (buffer.empty()) buffer.resize(65536);
            encode_bit(&coder, buffer.data(), label, value);
        } else if (command == "integer") {
            int proc, value; std::cin >> proc >> value;
            if (proc < 0 || proc > 12) return 2;
            jbig2enc_int(&coder, proc, value);
        } else if (command == "oob") {
            int proc; std::cin >> proc;
            if (proc < 0 || proc > 12) return 2;
            jbig2enc_oob(&coder, proc);
        } else if (command == "identifier") {
            int bits, value; std::cin >> bits >> value;
            if (bits < 0 || bits > 16 || value < 0 || value >= (1 << bits)) return 2;
            jbig2enc_iaid(&coder, bits, value);
        } else if (command == "finish") {
            jbig2enc_final(&coder);
            std::vector<uint8_t> bytes(jbig2enc_datasize(&coder));
            jbig2enc_tobuffer(&coder, bytes.data());
            for (auto byte : bytes) printf("%02x", byte);
            printf("\n");
            jbig2enc_flush(&coder);
            jbig2enc_reset(&coder); // External GB/GR contexts intentionally remain retained.
        } else return 2;
    }
    jbig2enc_dealloc(&coder);
}
