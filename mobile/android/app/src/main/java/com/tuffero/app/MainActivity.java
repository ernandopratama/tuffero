package com.tuffero.app;

import android.os.Bundle;
import androidx.activity.EdgeToEdge;
import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        EdgeToEdge.enable(this);
        // D-224: iframe pembayaran dan tautan intent:// e-wallet (lihat TufferoWebViewClient).
        getBridge().setWebViewClient(new TufferoWebViewClient(getBridge()));
    }
}
