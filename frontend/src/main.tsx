import React from 'react'
import ReactDOM from 'react-dom/client'
import { BrowserRouter } from 'react-router'
import { App } from './App'
import { AuthProvider } from './auth/AuthProvider'
import { resolveAuthAdapter } from './auth/adapters'
import '@fontsource-variable/inter'
import '@fontsource-variable/manrope'
import '@fontsource-variable/jetbrains-mono'
import './index.css'

void resolveAuthAdapter().then((adapter) => {
  ReactDOM.createRoot(document.getElementById('root')!).render(
    <React.StrictMode>
      <BrowserRouter>
        <AuthProvider adapter={adapter}>
          <App />
        </AuthProvider>
      </BrowserRouter>
    </React.StrictMode>,
  )
})
